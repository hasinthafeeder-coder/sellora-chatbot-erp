<?php

namespace App\Domain\Businesses\Services;

use App\Domain\Businesses\Enums\BusinessModule;
use App\Domain\Businesses\Exceptions\ModuleDisabledException;
use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Models\BusinessModuleEntitlement;
use App\Domain\Security\Services\SecurityAuditLogger;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Per-business module access. Reads are keyed by a server-resolved business id
 * (BusinessContext or the owning record of a job) — never by a client hint.
 *
 * Registered as a scoped singleton so the memo is reset per request / queued job.
 */
class ModuleEntitlementService
{
    /** @var array<int, array<string, bool>> */
    private array $memo = [];

    public function __construct(
        private readonly SecurityAuditLogger $audit,
    ) {}

    public function isEnabled(Business|int|null $business, BusinessModule $module): bool
    {
        $businessId = $business instanceof Business ? (int) $business->getKey() : (int) $business;
        if ($businessId <= 0) {
            return false;
        }

        return $this->forBusinessId($businessId)[$module->value];
    }

    /**
     * @throws ModuleDisabledException
     */
    public function assertEnabled(Business|int $business, BusinessModule $module): void
    {
        if (! $this->isEnabled($business, $module)) {
            throw new ModuleDisabledException($module);
        }
    }

    /**
     * Effective state for every module (stored override, else documented default).
     *
     * @return array<string, bool>
     */
    public function forBusiness(Business $business): array
    {
        return $this->forBusinessId((int) $business->getKey());
    }

    /**
     * @return array<string, bool>
     */
    private function forBusinessId(int $businessId): array
    {
        if (isset($this->memo[$businessId])) {
            return $this->memo[$businessId];
        }

        $stored = BusinessModuleEntitlement::query()
            ->where('business_id', $businessId)
            ->pluck('is_enabled', 'module')
            ->all();

        $effective = [];
        foreach (BusinessModule::cases() as $module) {
            $effective[$module->value] = array_key_exists($module->value, $stored)
                ? (bool) $stored[$module->value]
                : $module->defaultEnabled();
        }

        return $this->memo[$businessId] = $effective;
    }

    /**
     * Platform-admin update. Only modules whose effective state changes are written
     * and audited. Never deletes tenant data or disconnects external accounts.
     *
     * @param  array<string, bool>  $desired  module value => enabled
     * @return array<string, array{from: bool, to: bool}>  changed modules
     */
    public function update(Business $business, array $desired, User $admin): array
    {
        if (! $admin->isPlatformAdmin()) {
            throw new AuthorizationException('Only platform administrators can change module access.');
        }

        $changes = DB::transaction(function () use ($business, $desired, $admin): array {
            Business::query()->whereKey($business->getKey())->lockForUpdate()->firstOrFail();
            unset($this->memo[(int) $business->getKey()]);
            $current = $this->forBusiness($business);

            $changes = [];
            foreach ($desired as $key => $enabled) {
                $module = BusinessModule::from((string) $key);
                $enabled = (bool) $enabled;

                if ($current[$module->value] === $enabled) {
                    continue;
                }

                BusinessModuleEntitlement::query()->updateOrCreate(
                    ['business_id' => $business->getKey(), 'module' => $module->value],
                    ['is_enabled' => $enabled, 'updated_by_user_id' => $admin->getKey()],
                );
                $changes[$module->value] = ['from' => $current[$module->value], 'to' => $enabled];
            }

            return $changes;
        });

        unset($this->memo[(int) $business->getKey()]);

        foreach ($changes as $module => $change) {
            $this->audit->record(
                $change['to'] ? 'business.module.enabled' : 'business.module.disabled',
                $admin,
                $business,
                ['module' => $module, 'from' => $change['from'], 'to' => $change['to']],
            );
        }

        return $changes;
    }
}
