<?php

namespace App\Services\SupportAccess;

use App\Models\SupportSession;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * «Permitir acceso de soporte de RügerTek» (docs/operations/support-access.md#turning-it-off). On by default (no row
 * yet); every change is a row in `support_access_changes` (who and when), so the current state is the latest row (by
 * id: insertion order, which no clock or imported timestamp can reorder). Only the client's own administrators may
 * change it, never a support account. Turning it off closes every open support session at once; EnforceSupportSession
 * also checks it on every request of a support account.
 *
 * Sites RügerTek hosts and manages set `cms.support_access.client_can_disable` to false: the client still sees who
 * entered, when and why, but cannot turn it off, and the switch is ignored (a site that had it off is open to support
 * again); RügerTek cuts access by removing the console key from the site (SupportAccessKeys).
 */
class SupportAccessSwitch
{
    public const END_REASON = 'disabled';

    /** @var object{allowed: bool|int, user_name: string, changed_at: string}|false|null */
    private object|false|null $latest = false;

    public function allowed(): bool
    {
        if (! self::clientCanDisable()) {
            return true;
        }
        $latest = $this->latest();

        return $latest === null || (bool) $latest->allowed;
    }

    /** False on sites RügerTek hosts: the client cannot turn support access off (RUWEB_SUPPORT_CLIENT_CAN_DISABLE). */
    public static function clientCanDisable(): bool
    {
        return (bool) config('cms.support_access.client_can_disable', true);
    }

    /** @return array{allowed: bool, client_can_disable: bool, changed_by: ?string, changed_at: ?Carbon} */
    public function state(): array
    {
        $latest = $this->latest();

        return [
            'allowed' => $this->allowed(),
            'client_can_disable' => self::clientCanDisable(),
            'changed_by' => $latest?->user_name,
            'changed_at' => $latest === null ? null : Carbon::parse($latest->changed_at),
        ];
    }

    /** Who may change it: an administrator of the client, never a RügerTek support account, and only where the client may. */
    public function canChange(?User $user): bool
    {
        return self::clientCanDisable() && $user !== null && $user->isAdmin() && ! $user->isSupport();
    }

    /** @return int support sessions closed by this change */
    public function set(bool $allowed, User $by, Request $request): int
    {
        if (! $this->canChange($by)) {
            throw new InvalidArgumentException('Only an administrator of the client can change support access.');
        }
        $closed = DB::transaction(function () use ($allowed, $by, $request): int {
            $now = Carbon::now();
            DB::table('support_access_changes')->insert([
                'allowed' => $allowed,
                'user_id' => $by->id,
                'user_name' => mb_substr((string) $by->name, 0, 255),
                'ip' => $request->ip(),
                'changed_at' => $now,
            ]);

            if ($allowed) {
                return 0;
            }
            // A session whose time ran out with no later request is still open in the table: it expired, at its expiry.
            SupportSession::query()->whereNull('ended_at')->where('expires_at', '<=', $now)
                ->update(['ended_at' => DB::raw('expires_at'), 'end_reason' => 'expired']);

            return SupportSession::query()->whereNull('ended_at')
                ->update(['ended_at' => $now, 'end_reason' => self::END_REASON]);
        });
        $this->latest = false;
        Log::info($allowed ? 'Support access turned on.' : 'Support access turned off.', ['user' => $by->id, 'closed_sessions' => $closed]);

        return $closed;
    }

    /** @return object{allowed: bool|int, user_name: string, changed_at: string}|null */
    private function latest(): ?object
    {
        if ($this->latest === false) {
            $this->latest = DB::table('support_access_changes')->orderByDesc('id')->first();
        }

        return $this->latest;
    }
}
