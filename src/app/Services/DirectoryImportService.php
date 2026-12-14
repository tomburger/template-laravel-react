<?php

namespace App\Services;

use App\Mail\ResetPasswordMailable;
use App\Mail\VerifyEmailMailable;
use App\Models\Location;
use App\Models\Member;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Throwable;

class DirectoryImportService
{
    public function __construct(private readonly MailService $mail)
    {
    }

    public function preview(string $kind, array $rows, User $actor, ?Location $location = null): array
    {
        $plans = $this->plans($kind, $rows, $location);

        return [
            'rows' => $this->present($plans),
            'unchanged' => count(array_filter($plans, fn ($plan) => $plan['action'] === 'unchanged')),
            'signature' => $this->signature($kind, $plans, $actor, $location),
        ];
    }

    public function apply(string $kind, array $rows, string $signature, User $actor, ?Location $location = null): array
    {
        try {
            $result = DB::transaction(function () use ($kind, $rows, $signature, $actor, $location) {
                $plans = $this->plans($kind, $rows, $location, true);
                abort_unless(hash_equals($this->signature($kind, $plans, $actor, $location), $signature), 409, 'The import preview is no longer valid. Preview the file again.');
                $counts = ['created' => 0, 'updated' => 0, 'linked' => 0, 'invalid' => 0, 'unchanged' => 0];
                $invitations = [];
                foreach ($plans as $plan) {
                    $action = $plan['action'];
                    if ($action === 'invalid') {
                        $counts['invalid']++;
                        continue;
                    }
                    if ($action === 'unchanged') {
                        $counts['unchanged']++;
                        continue;
                    }
                    $data = $plan['values'];
                    if ($kind === 'units') {
                        if ($action === 'update') {
                            Unit::findOrFail($plan['id'])->update(['category' => $data['category'] === '' ? null : $data['category']]);
                        } else {
                            $location->units()->create(['code' => $data['code'], 'category' => $data['category'] === '' ? null : $data['category']]);
                        }
                    } else {
                        if ($action === 'create') {
                            $user = User::create([
                                'name' => $data['first_name'].' '.$data['last_name'],
                                'email' => $data['email'], 'password' => Str::random(64),
                            ]);
                            $verifyToken = $user->generateEmailVerificationToken();
                            $resetToken = $user->generatePasswordResetToken();
                            $invitations[] = ['user' => $user, 'verify' => $verifyToken, 'reset' => $resetToken];
                        } else {
                            $user = User::findOrFail($plan['id']);
                        }
                        $memberData = [
                            'first_name' => $data['first_name'], 'last_name' => $data['last_name'],
                            'phone_number' => $data['phone_number'] === '' ? null : $data['phone_number'],
                            'category' => $data['category'] === '' ? null : $data['category'],
                        ];
                        if ($action === 'update') {
                            Member::findOrFail($user->id)->update($memberData);
                        } else {
                            Member::create(['id' => $user->id] + $memberData);
                        }
                    }
                    $counts[$action === 'create' ? 'created' : ($action === 'link' ? 'linked' : 'updated')]++;
                }

                return ['counts' => $counts, 'invitations' => $invitations];
            });
        } catch (UniqueConstraintViolationException $exception) {
            report($exception);
            abort(409, 'Data changed during import. Preview the file again.');
        }

        $failures = [];
        foreach ($result['invitations'] as $invitation) {
            $user = $invitation['user'];
            foreach ([
                'verification' => new VerifyEmailMailable($user, $invitation['verify']),
                'password' => new ResetPasswordMailable($user, $invitation['reset']),
            ] as $type => $message) {
                try {
                    if (! $this->mail->send($user->email, $user->name, $message)) {
                        $failures[] = ['email' => $user->email, 'type' => $type];
                    }
                } catch (Throwable $exception) {
                    report($exception);
                    $failures[] = ['email' => $user->email, 'type' => $type];
                }
            }
        }

        return $result['counts'] + ['email_failures' => $failures];
    }

    private function plans(string $kind, array $rows, ?Location $location, bool $lock = false): array
    {
        if ($kind === 'members') {
            $usersQuery = User::query()->select(['id', 'email', 'is_deactivated', 'updated_at'])->orderBy('id');
            $membersQuery = Member::query()->orderBy('id');
            if ($lock) {
                $usersQuery->lockForUpdate();
                $membersQuery->lockForUpdate();
            }
            $members = $membersQuery->get()->keyBy('id');
            $existing = [];
            foreach ($usersQuery->get() as $user) {
                $existing[mb_strtolower(trim($user->email))][] = [$user, $members->get($user->id)];
            }
        } else {
            $query = $location->units()->orderBy('id');
            if ($lock) {
                $query->lockForUpdate();
            }
            $existing = [];
            foreach ($query->get() as $unit) {
                $existing[mb_strtolower(trim($unit->code))][] = $unit;
            }
        }

        $keyColumn = $kind === 'members' ? 'email' : 'code';
        $counts = [];
        foreach ($rows as $row) {
            $key = mb_strtolower($row['values'][$keyColumn]);
            if ($key !== '') {
                $counts[$key] = ($counts[$key] ?? 0) + 1;
            }
        }
        $plans = [];
        foreach ($rows as $row) {
            $values = $row['values'];
            $key = mb_strtolower($values[$keyColumn]);
            $rules = $kind === 'members' ? [
                'email' => 'required|string|email|max:255',
                'first_name' => 'required|string|max:100',
                'last_name' => 'required|string|max:100',
                'phone_number' => 'nullable|string|max:50',
                'category' => 'nullable|string|max:100',
            ] : ['code' => 'required|string|max:50', 'category' => 'nullable|string|max:100'];
            $validator = Validator::make($values, $rules);
            $errors = array_merge($row['errors'], $validator->errors()->all());
            if (($counts[$key] ?? 0) > 1) {
                $errors[] = 'Duplicate value in this workbook.';
            }
            $matches = $existing[$key] ?? [];
            if (count($matches) > 1) {
                $errors[] = 'Multiple existing records match this value.';
            }
            $id = null;
            $snapshot = null;
            $before = null;
            $action = 'create';
            if (count($matches) === 1 && $kind === 'members') {
                [$user, $member] = $matches[0];
                if ($user->is_deactivated) {
                    $errors[] = 'The matching account is deactivated.';
                }
                $id = $user->id;
                $snapshot = [$user->email, $user->is_deactivated, $user->updated_at, $member?->toArray()];
                $before = $member ? [
                    'first_name' => $member->first_name, 'last_name' => $member->last_name,
                    'phone_number' => $member->phone_number, 'category' => $member->category,
                ] : null;
                $action = $member ? 'update' : 'link';
            } elseif (count($matches) === 1) {
                $unit = $matches[0];
                $id = $unit->id;
                $snapshot = [$unit->code, $unit->category, $unit->updated_at];
                $before = ['category' => $unit->category];
                $action = 'update';
            }
            if ($action === 'update' && $before !== null) {
                $unchanged = true;
                foreach ($before as $field => $value) {
                    if (($value ?? '') !== $values[$field]) {
                        $unchanged = false;
                        break;
                    }
                }
                if ($unchanged) {
                    $action = 'unchanged';
                }
            }
            $plans[] = [
                'row' => $row['row'], 'identifier' => $values[$kind === 'members' ? 'email' : 'code'],
                'action' => $errors ? 'invalid' : $action, 'errors' => $errors,
                'values' => $values, 'before' => $before, 'id' => $id, 'snapshot' => $snapshot,
            ];
        }

        return $plans;
    }

    private function present(array $plans): array
    {
        return array_values(array_map(fn ($plan) => [
            'row' => $plan['row'], 'identifier' => $plan['identifier'],
            'action' => $plan['action'], 'errors' => $plan['errors'],
            'values' => $plan['values'], 'before' => $plan['before'],
        ], array_filter($plans, fn ($plan) => $plan['action'] !== 'unchanged')));
    }

    private function signature(string $kind, array $plans, User $actor, ?Location $location): string
    {
        return hash_hmac('sha256', json_encode([$kind, $actor->id, $location?->id, $plans], JSON_THROW_ON_ERROR), config('app.key'));
    }
}
