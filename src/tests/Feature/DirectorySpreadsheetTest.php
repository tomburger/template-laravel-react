<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\Member;
use App\Models\User;
use App\Services\MailService;
use App\Services\SpreadsheetService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\UploadedFile;
use Illuminate\Mail\Mailable;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class DirectorySpreadsheetTest extends TestCase
{
    use RefreshDatabase;

    public function createApplication()
    {
        $app = require __DIR__.'/../../bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        $app['config']->set('database.default', 'sqlite');
        $app['config']->set('database.connections.sqlite.database', ':memory:');
        $app['config']->set('cache.limiter', 'array');
        $app['config']->set('app.key', 'spreadsheet-test-key');
        $this->mockConsoleOutput = false;

        return $app;
    }

    private function workbook(array $columns, array $rows): UploadedFile
    {
        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet();
        foreach (array_merge([$columns], $rows) as $rowIndex => $row) {
            foreach ($row as $columnIndex => $value) {
                $sheet->setCellValueExplicit([$columnIndex + 1, $rowIndex + 1], $value, DataType::TYPE_STRING);
            }
        }
        $path = tempnam(sys_get_temp_dir(), 'xlsx-test-');
        try {
            (new Xlsx($book))->save($path);
            return UploadedFile::fake()->createWithContent('import.xlsx', file_get_contents($path));
        } finally {
            $book->disconnectWorksheets();
            unlink($path);
        }
    }

    public function test_member_preview_apply_and_delivery_failures(): void
    {
        $manager = User::create(['name' => 'Manager', 'email' => 'manager@example.test', 'password' => 'password']);
        $manager->forceFill(['is_community_manager' => true])->save();
        $existing = User::create(['name' => 'Existing', 'email' => 'Existing@example.test', 'password' => 'password']);
        $member = Member::create(['id' => $existing->id, 'first_name' => 'Old', 'last_name' => 'Name']);
        $this->app->instance(MailService::class, new class extends MailService {
            private int $calls = 0;

            public function send(string $recipientEmail, string $recipientName, Mailable $mailable): bool
            {
                return ++$this->calls !== 1;
            }
        });
        $rows = [
            ['existing@example.test', 'New', 'Name', '00123', 'A'],
            ['new@example.test', 'First', 'Last', '0099', ''],
            ['duplicate@example.test', 'A', 'B', '', ''],
            ['DUPLICATE@example.test', 'C', 'D', '', ''],
            ['bad-email', 'X', 'Y', '', ''],
        ];
        $file = fn () => $this->workbook(SpreadsheetService::MEMBER_COLUMNS, $rows);
        $this->actingAs($manager, 'sanctum');
        $preview = $this->postJson('/api/members/spreadsheet/preview', ['file' => $file()])
            ->assertOk()->assertJsonPath('rows.0.action', 'update')->assertJsonPath('rows.1.action', 'create')
            ->assertJsonPath('rows.2.action', 'invalid')->assertJsonPath('rows.3.action', 'invalid')
            ->assertJsonPath('rows.4.action', 'invalid')->json();
        $this->assertSame('Old', $member->fresh()->first_name);
        $this->assertDatabaseMissing('users', ['email' => 'new@example.test']);
        $this->postJson('/api/members/spreadsheet/import', ['file' => $file(), 'signature' => $preview['signature']])
            ->assertOk()->assertJsonPath('created', 1)->assertJsonPath('updated', 1)->assertJsonPath('invalid', 3)
            ->assertJsonPath('email_failures.0.email', 'new@example.test')->assertJsonPath('email_failures.0.type', 'verification');
        $this->assertSame('00123', $member->fresh()->phone_number);
        $new = User::where('email', 'new@example.test')->firstOrFail();
        $this->assertNull($new->email_verified_at);
        $this->assertNull($new->privacy_consent_at);
        $this->assertNotNull($new->email_verification_token);
        $this->assertNotNull($new->password_reset_token);
        $this->assertSame('0099', $new->member->phone_number);
    }

    public function test_stale_preview_and_changed_file_are_rejected(): void
    {
        $manager = User::create(['name' => 'Manager', 'email' => 'manager@example.test', 'password' => 'password']);
        $manager->forceFill(['is_community_manager' => true])->save();
        $person = User::create(['name' => 'Person', 'email' => 'person@example.test', 'password' => 'password']);
        $member = Member::create(['id' => $person->id, 'first_name' => 'Old', 'last_name' => 'Name']);
        $rows = [['person@example.test', 'New', 'Name', '', '']];
        $file = fn ($data) => $this->workbook(SpreadsheetService::MEMBER_COLUMNS, $data);
        $this->actingAs($manager, 'sanctum');
        $signature = $this->postJson('/api/members/spreadsheet/preview', ['file' => $file($rows)])->assertOk()->json('signature');
        $this->postJson('/api/members/spreadsheet/import', [
            'file' => $file([['person@example.test', 'Other', 'Name', '', '']]), 'signature' => $signature,
        ])->assertStatus(409);
        $member->update(['first_name' => 'Changed']);
        $this->postJson('/api/members/spreadsheet/import', ['file' => $file($rows), 'signature' => $signature])->assertStatus(409);
        $this->assertSame('Changed', $member->fresh()->first_name);
    }

    public function test_member_import_omits_unchanged_rows_but_keeps_changes_and_errors(): void
    {
        $manager = User::create(['name' => 'Manager', 'email' => 'manager@example.test', 'password' => 'password']);
        $manager->forceFill(['is_community_manager' => true])->save();
        $user = User::create(['name' => 'Person', 'email' => 'person@example.test', 'password' => 'password']);
        $member = Member::create(['id' => $user->id, 'first_name' => 'First', 'last_name' => 'Last', 'phone_number' => '0']);
        $other = User::create(['name' => 'Other', 'email' => 'other@example.test', 'password' => 'password']);
        $changed = Member::create(['id' => $other->id, 'first_name' => 'Old', 'last_name' => 'Name']);
        $rows = [
            ['PERSON@example.test', 'First', 'Last', '0', ''],
            ['other@example.test', 'New', 'Name', '', '0'],
            ['bad-email', 'X', 'Y', '', ''],
        ];
        $file = fn () => $this->workbook(SpreadsheetService::MEMBER_COLUMNS, $rows);
        $this->actingAs($manager, 'sanctum');
        $signature = $this->postJson('/api/members/spreadsheet/preview', ['file' => $file()])
            ->assertOk()->assertJsonPath('unchanged', 1)->assertJsonCount(2, 'rows')
            ->assertJsonPath('rows.0.row', 3)->assertJsonPath('rows.0.action', 'update')
            ->assertJsonPath('rows.1.action', 'invalid')->json('signature');
        $updatedIds = [];
        Member::updated(function (Member $updated) use (&$updatedIds) {
            $updatedIds[] = $updated->id;
        });
        $this->postJson('/api/members/spreadsheet/import', ['file' => $file(), 'signature' => $signature])
            ->assertOk()->assertJsonPath('unchanged', 1)->assertJsonPath('updated', 1)->assertJsonPath('invalid', 1);
        $this->assertSame([$changed->id], $updatedIds);
        $this->assertSame('0', $member->fresh()->phone_number);
        $this->assertSame('0', $changed->fresh()->category);
    }

    public function test_unchanged_unit_rows_are_omitted_and_still_protected_by_the_preview_signature(): void
    {
        $owner = User::create(['name' => 'Owner', 'email' => 'owner@example.test', 'password' => 'password']);
        $location = Location::create(['name' => 'Garden']);
        $location->owners()->attach($owner);
        $unchanged = $location->units()->create(['code' => 'a01', 'category' => null]);
        $location->units()->create(['code' => 'B02', 'category' => 'Old']);
        $url = "/api/locations/{$location->id}/units/spreadsheet";
        $rows = [['A01', ''], ['b02', '0']];
        $file = fn () => $this->workbook(SpreadsheetService::UNIT_COLUMNS, $rows);
        $this->actingAs($owner, 'sanctum');
        $signature = $this->postJson("{$url}/preview", ['file' => $file()])->assertOk()
            ->assertJsonPath('unchanged', 1)->assertJsonCount(1, 'rows')
            ->assertJsonPath('rows.0.identifier', 'b02')->assertJsonPath('rows.0.action', 'update')->json('signature');
        $unchanged->update(['category' => 'Changed after preview']);
        $this->postJson("{$url}/import", ['file' => $file(), 'signature' => $signature])->assertStatus(409);
        $this->assertDatabaseHas('units', ['location_id' => $location->id, 'code' => 'B02', 'category' => 'Old']);

        $signature = $this->postJson("{$url}/preview", ['file' => $file()])->assertOk()
            ->assertJsonPath('unchanged', 0)->json('signature');
        $this->postJson("{$url}/import", ['file' => $file(), 'signature' => $signature])
            ->assertOk()->assertJsonPath('updated', 2)->assertJsonPath('unchanged', 0);
        $this->assertDatabaseHas('units', ['location_id' => $location->id, 'code' => 'B02', 'category' => '0']);

        $this->postJson("{$url}/preview", ['file' => $file()])->assertOk()
            ->assertJsonPath('unchanged', 2)->assertJsonCount(0, 'rows');
    }

    public function test_duplicate_unchanged_rows_are_still_reported_as_invalid(): void
    {
        $owner = User::create(['name' => 'Owner', 'email' => 'owner@example.test', 'password' => 'password']);
        $location = Location::create(['name' => 'Garden']);
        $location->owners()->attach($owner);
        $location->units()->create(['code' => 'A', 'category' => null]);
        $file = $this->workbook(SpreadsheetService::UNIT_COLUMNS, [['A', ''], ['a', '']]);
        $this->actingAs($owner, 'sanctum')->postJson("/api/locations/{$location->id}/units/spreadsheet/preview", ['file' => $file])
            ->assertOk()->assertJsonPath('unchanged', 0)->assertJsonCount(2, 'rows')
            ->assertJsonPath('rows.0.action', 'invalid')->assertJsonPath('rows.1.action', 'invalid');
    }

    public function test_existing_accounts_are_linked_but_deactivated_accounts_are_skipped(): void
    {
        $manager = User::create(['name' => 'Manager', 'email' => 'manager@example.test', 'password' => 'password']);
        $manager->forceFill(['is_community_manager' => true])->save();
        $existing = User::create(['name' => 'Existing', 'email' => 'existing@example.test', 'password' => 'password']);
        $disabled = User::create(['name' => 'Disabled', 'email' => 'disabled@example.test', 'password' => 'password']);
        $disabled->forceFill(['is_deactivated' => true])->save();
        $rows = [['EXISTING@example.test', 'First', 'Last', '', ''], ['disabled@example.test', 'No', 'Access', '', '']];
        $file = fn () => $this->workbook(SpreadsheetService::MEMBER_COLUMNS, $rows);
        $this->actingAs($manager, 'sanctum');
        $signature = $this->postJson('/api/members/spreadsheet/preview', ['file' => $file()])->assertOk()
            ->assertJsonPath('rows.0.action', 'link')->assertJsonPath('rows.1.action', 'invalid')->json('signature');
        $this->postJson('/api/members/spreadsheet/import', ['file' => $file(), 'signature' => $signature])
            ->assertOk()->assertJsonPath('linked', 1)->assertJsonPath('invalid', 1)->assertJsonCount(0, 'email_failures');
        $this->assertDatabaseHas('members', ['id' => $existing->id, 'first_name' => 'First']);
        $this->assertDatabaseMissing('members', ['id' => $disabled->id]);
    }

    public function test_unit_import_scope_permissions_and_case_matching(): void
    {
        $owner = User::create(['name' => 'Owner', 'email' => 'owner@example.test', 'password' => 'password']);
        $other = User::create(['name' => 'Other', 'email' => 'other@example.test', 'password' => 'password']);
        $location = Location::create(['name' => 'Garden']);
        $location->owners()->attach($owner);
        $unit = $location->units()->create(['code' => 'a01', 'category' => 'Old']);
        $url = "/api/locations/{$location->id}/units/spreadsheet";
        $file = fn () => $this->workbook(SpreadsheetService::UNIT_COLUMNS, [['A01', 'New'], ['002', '']]);
        $this->actingAs($other, 'sanctum')->postJson("{$url}/preview", ['file' => $file()])->assertForbidden();
        $this->actingAs($owner, 'sanctum');
        $signature = $this->postJson("{$url}/preview", ['file' => $file()])->assertOk()
            ->assertJsonPath('rows.0.action', 'update')->json('signature');
        $this->postJson("{$url}/import", ['file' => $file(), 'signature' => $signature])
            ->assertOk()->assertJsonPath('updated', 1)->assertJsonPath('created', 1);
        $this->assertSame('a01', $unit->fresh()->code);
        $this->assertSame('New', $unit->fresh()->category);
        $this->assertDatabaseHas('units', ['location_id' => $location->id, 'code' => '002']);
    }

    public function test_invalid_files_and_member_permissions(): void
    {
        $user = User::create(['name' => 'User', 'email' => 'user@example.test', 'password' => 'password']);
        $this->actingAs($user, 'sanctum')->postJson('/api/members/spreadsheet/preview', [
            'file' => UploadedFile::fake()->createWithContent('bad.xlsx', 'invalid'),
        ])->assertForbidden();
        $user->forceFill(['is_community_manager' => true])->save();
        $this->postJson('/api/members/spreadsheet/preview', [
            'file' => UploadedFile::fake()->createWithContent('bad.xlsx', 'invalid'),
        ])->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->postJson('/api/members/spreadsheet/preview', [
            'file' => $this->workbook(['wrong'], []),
        ])->assertUnprocessable()->assertJsonValidationErrors('file');
    }

    public function test_export_is_filtered_and_preserves_text_without_executing_formulas(): void
    {
        $manager = User::create(['name' => 'Manager', 'email' => 'manager@example.test', 'password' => 'password']);
        $manager->forceFill(['is_community_manager' => true])->save();
        $person = User::create(['name' => 'Person', 'email' => 'person@example.test', 'password' => 'password']);
        $member = Member::create(['id' => $person->id, 'first_name' => '=1+1', 'last_name' => 'Name', 'phone_number' => '00123']);
        Member::create(['id' => $manager->id, 'first_name' => 'Other', 'last_name' => 'Member']);
        $this->actingAs($manager, 'sanctum');
        $content = $this->postJson('/api/members/spreadsheet/export', ['ids' => [$member->id]])->assertOk()->streamedContent();
        $path = tempnam(sys_get_temp_dir(), 'xlsx-test-');
        try {
            file_put_contents($path, $content);
            $book = IOFactory::createReader('Xlsx')->load($path);
            $sheet = $book->getActiveSheet();
            $this->assertSame(2, $sheet->getHighestDataRow());
            $this->assertSame('=1+1', $sheet->getCell('B2')->getValue());
            $this->assertSame(DataType::TYPE_STRING, $sheet->getCell('B2')->getDataType());
            $this->assertSame('00123', $sheet->getCell('D2')->getValue());
            $book->disconnectWorksheets();
        } finally {
            unlink($path);
        }
    }

    public function test_formula_and_numeric_codes_are_rejected_in_preview(): void
    {
        $owner = User::create(['name' => 'Owner', 'email' => 'owner@example.test', 'password' => 'password']);
        $location = Location::create(['name' => 'Garden']);
        $location->owners()->attach($owner);
        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet();
        $sheet->fromArray([['code', 'category'], ['=1+1', 'A'], [123, 'B']]);
        $path = tempnam(sys_get_temp_dir(), 'xlsx-test-');
        try {
            (new Xlsx($book))->save($path);
            $file = UploadedFile::fake()->createWithContent('import.xlsx', file_get_contents($path));
        } finally {
            $book->disconnectWorksheets();
            unlink($path);
        }
        $this->actingAs($owner, 'sanctum')->postJson("/api/locations/{$location->id}/units/spreadsheet/preview", ['file' => $file])
            ->assertOk()->assertJsonPath('rows.0.action', 'invalid')->assertJsonPath('rows.1.action', 'invalid');
        $this->assertDatabaseCount('units', 0);
    }
}
