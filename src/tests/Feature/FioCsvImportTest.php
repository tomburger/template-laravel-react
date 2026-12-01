<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

class FioCsvImportTest extends TestCase
{
    use RefreshDatabase;

    public function createApplication()
    {
        $app = require __DIR__.'/../../bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        $app['config']->set('database.default', 'sqlite');
        $app['config']->set('database.connections.sqlite.database', ':memory:');
        $this->mockConsoleOutput = false;

        return $app;
    }

    private function upload(string $contents): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('payments.csv', $contents);
    }

    public function test_imports_valid_rows_skips_identical_and_reports_invalid_and_conflicting_rows(): void
    {
        $manager = User::create(['name' => 'Pricing', 'email' => 'pricing@example.test', 'password' => 'password']);
        $manager->forceFill(['is_pricing_manager' => true])->save();
        $header = "ID pohybu;Datum;Objem;Měna;VS;Zpráva pro příjemce;Typ;ID pokynu;\n";
        $row = "123;31.07.2012;15,25;CZK;0012;\"Text; \"\"quoted\"\"\";Příjem;987\n";
        $csv = "\xEF\xBB\xBFaccountId;123456\n\n".$header.$row.$row
            ."123;31.07.2012;20,00;CZK;0012;;Příjem;987\n"
            ."124;31.02.2012;1,00;CZK;;;Příjem;987\n"
            ."125;01.08.2012;-2,00;CZK;;;Platba;988;\n";

        $this->actingAs($manager, 'sanctum')->postJson('/api/payments/import', ['file' => $this->upload($csv)])
            ->assertOk()->assertJsonPath('imported', 2)->assertJsonPath('duplicates', 1)
            ->assertJsonCount(2, 'errors')->assertJsonPath('errors.0.line', 6)->assertJsonPath('errors.1.line', 7);
        $this->assertDatabaseHas('payments', [
            'external_id' => '123', 'paid_at' => '2012-07-31', 'amount' => 15.25,
            'variable_symbol' => '0012', 'message' => 'Text; "quoted"', 'source' => 'bank',
        ]);
        $this->assertDatabaseHas('payments', ['external_id' => '125', 'amount' => -2, 'currency' => 'CZK']);
        $this->assertDatabaseCount('settlements', 0);

        $this->postJson('/api/payments/import', ['file' => $this->upload($header.$row)])
            ->assertOk()->assertJsonPath('imported', 0)->assertJsonPath('duplicates', 1);
        $this->assertSame(2, DB::table('payments')->count());
    }

    public function test_rejects_bad_headers_and_restricts_import_access(): void
    {
        $file = "ID pohybu;Datum;Objem;Měna;Typ;Unknown\n";
        $this->postJson('/api/payments/import', ['file' => $this->upload($file)])->assertUnauthorized();
        $user = User::create(['name' => 'Member', 'email' => 'member@example.test', 'password' => 'password']);
        $this->actingAs($user, 'sanctum')->postJson('/api/payments/import', ['file' => $this->upload($file)])->assertForbidden();
        $user->forceFill(['is_pricing_manager' => true])->save();
        $this->postJson('/api/payments/import', ['file' => $this->upload($file)])->assertUnprocessable();
        $this->assertDatabaseCount('payments', 0);
    }
}
