<?php

namespace App\Services;

use App\Enums\UserStatusEnum;
use App\Models\Employee;
use App\Models\FcmToken;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Whether an account may be used at all, asked at every door: sign-in
 * (Keycloak, LDAP), every panel request, every mobile request, and before
 * anything is sent to the person.
 *
 * Somebody who left has no way in, whatever else is still open for them.
 * The person is looked up fresh each time, so nothing waits for a job.
 */
class AccountAccess
{
    public function mayEnter(User $user): bool
    {
        return $user->status === UserStatusEnum::ACTIVE
            && ! $user->trashed()
            && ! $this->hasLeft($user);
    }

    /**
     * HR knows the person behind the account and none of their records is
     * working any more. An account HR does not know has not left.
     *
     * The surest link decides (Keycloak id, TC, HR record, e-mail). A weaker
     * one only counts when it shows the same person: an address handed on to
     * a colleague must not keep the old account open.
     */
    public function hasLeft(User $user): bool
    {
        if (self::isBreakGlass($user)) {
            return false;
        }

        $person = null;

        foreach ($this->links($user) as [$column, $value]) {
            $records = Employee::withTrashed()->where($column, $value)->get();

            if ($records->isEmpty()) {
                continue;
            }

            $records = $this->withSameTc($records);

            if ($person === null) {
                $person = $records;
            } else {
                $records = $records->filter(fn (Employee $record): bool => $person->contains(fn (Employee $known): bool => self::samePerson($known, $record)));
            }

            if ($records->contains(fn (Employee $record): bool => $record->isWorking())) {
                return false;
            }
        }

        return $person !== null;
    }

    /**
     * For an account HR cannot be linked to: everybody of that name in HR
     * has left. Asked at sign-in and by the regular sweep (reads all names).
     */
    public function namesakesLeft(User $user): bool
    {
        if (self::isBreakGlass($user) || $this->isKnownToHr($user) || ($name = self::fold($user->name)) === '') {
            return false;
        }

        $namesakes = Employee::withTrashed()->get(['id', 'name', 'status', 'exit_date', 'deleted_at'])
            ->filter(fn (Employee $record): bool => self::fold($record->name) === $name);

        return $namesakes->isNotEmpty() && $namesakes->doesntContain(fn (Employee $record): bool => $record->isWorking());
    }

    public function isKnownToHr(User $user): bool
    {
        foreach ($this->links($user) as [$column, $value]) {
            if (Employee::withTrashed()->where($column, $value)->exists()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Everything open for the account ends now: panel sessions, the phones
     * and browsers that get its notices, and the "online" mark.
     */
    public function shutOut(User $user): void
    {
        if (config('session.driver') === 'database') {
            DB::connection(config('session.connection'))->table(config('session.table', 'sessions'))->where('user_id', $user->id)->delete();
        }

        FcmToken::query()->where('user_id', $user->id)->update(['is_active' => false]);

        User::withoutGlobalScopes()->whereKey($user->id)->toBase()->update([
            'remember_token' => Str::random(60),
            'online_until' => null,
        ]);
    }

    /**
     * The system administrator of config app.admin: not a person of HR.
     */
    public static function isBreakGlass(User $user): bool
    {
        return self::isBreakGlassName($user->username);
    }

    public static function isBreakGlassName(?string $username): bool
    {
        return filled($username) && Str::lower($username) === Str::lower((string) config('app.admin.username'));
    }

    /**
     * @return array<int, array{0: string, 1: string}>
     */
    private function links(User $user): array
    {
        return array_values(array_filter([
            ['keycloak_sub', $user->keycloak_sub],
            ['tc_no', $user->tc_no],
            ['employee_id', $user->employee_id],
            ['email', $user->realEmail()],
        ], fn (array $link): bool => filled($link[1])));
    }

    /**
     * @param  Collection<int, Employee>  $records
     * @return Collection<int, Employee>
     */
    private function withSameTc(Collection $records): Collection
    {
        $tcs = $records->pluck('tc_no')->filter()->unique();

        return $tcs->isEmpty() ? $records : $records
            ->merge(Employee::withTrashed()->whereIn('tc_no', $tcs)->get())
            ->unique('id')
            ->values();
    }

    private static function samePerson(Employee $one, Employee $other): bool
    {
        if (filled($one->tc_no) && filled($other->tc_no)) {
            return $one->tc_no === $other->tc_no;
        }

        $first = array_filter(explode(' ', self::fold($one->name)));
        $second = array_filter(explode(' ', self::fold($other->name)));

        // "Ali Veli" and "Ali Can Veli": HR writes the second name at times.
        return min(count($first), count($second)) >= 2
            && (array_diff($first, $second) === [] || array_diff($second, $first) === []);
    }

    /**
     * "ALİ ŞAHİN" and "Ali Sahin" are the same name.
     */
    private static function fold(?string $name): string
    {
        return Str::squish(Str::lower(Str::ascii((string) $name)));
    }
}
