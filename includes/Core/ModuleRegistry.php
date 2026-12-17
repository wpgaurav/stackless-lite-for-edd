<?php

namespace StacklessEDD\Core;

defined('ABSPATH') || exit;

final class ModuleRegistry
{
    public const OPTION = 'stackless_edd_enabled_modules';

    /** Module id => true while switching it on failed in setup (tables). Cleared once it switches on. */
    public const TOGGLE_FAILURES = 'stackless_edd_toggle_failures';

    /** @var int Depth of withLock() in this request: a module installing under the lock may switch itself on. */
    private $lockDepth = 0;

    /** @var array<string, Module> */
    private $modules = [];

    /** @var array<string, string> module id => reason it did not boot */
    private $blocked = [];

    /** @var array<string, bool> */
    private $booted = [];

    public function discover(): void
    {
        foreach (glob(STACKLESS_EDD_PLUGIN_PATH . 'includes/Modules/*/Module.php') ?: [] as $file) {
            $dir = basename(dirname($file));
            $class = 'StacklessEDD\\Modules\\' . $dir . '\\Module';
            if (!class_exists($class)) {
                continue;
            }
            $module = new $class();
            if ($module instanceof Module) {
                $this->modules[$module->id()] = $module;
            }
        }
        ksort($this->modules);
    }

    /** @return array<string, Module> */
    public function all(): array
    {
        return $this->modules;
    }

    public function get(string $id): ?Module
    {
        return $this->modules[$id] ?? null;
    }

    public function enabledIds(): array
    {
        $stored = get_option(self::OPTION, null);
        if (!is_array($stored)) {
            $stored = [];
            foreach ($this->modules as $id => $module) {
                if ($module->enabledByDefault()) {
                    $stored[] = $id;
                }
            }
        }
        return array_values(array_intersect($stored, array_keys($this->modules)));
    }

    public function isEnabled(string $id): bool
    {
        return in_array($id, $this->enabledIds(), true);
    }

    public function isActive(string $id): bool
    {
        return !empty($this->booted[$id]);
    }

    /**
     * Stores the enabled modules. Ids of modules this build does not have (the Pro modules, when
     * Stackless Lite runs on a site that had Stackless for EDD) are kept, so they come back on upgrade.
     */
    public function setEnabled(array $ids): void
    {
        $this->withLock(function () use ($ids): array {
            $this->saveList(self::mergeEnabled(get_option(self::OPTION, null), $ids, array_keys($this->modules)));
            return $ids;
        });
    }

    /** update_option() returns false both for "unchanged" and for a failed write: tell them apart. */
    private function saveList(array $ids): void
    {
        if (!update_option(self::OPTION, $ids) && get_option(self::OPTION, null) !== $ids) {
            throw new \RuntimeException('The enabled modules list was not saved.');
        }
    }

    /**
     * Runs a read-merge-save of the module list under a MySQL/MariaDB advisory lock named for this
     * site's database and options table, so two dashboard toggles (or a toggle and an upgrade) never
     * overwrite each other. The connection owns the lock: a request that dies releases it.
     *
     * @template T
     * @param callable(): T $write
     * @return T
     */
    private function withLock(callable $write)
    {
        global $wpdb;
        if ($this->lockDepth > 0) {
            return $write();
        }
        $key = 'stackless_edd_modules_' . md5((isset($wpdb->dbname) ? (string) $wpdb->dbname : '') . ':' . (string) $wpdb->options);
        if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $key)) !== 1) {
            throw new \RuntimeException('The enabled modules list is busy.');
        }
        $this->lockDepth++;
        try {
            // Drop what this request cached before it waited: another request may have saved since.
            foreach (['alloptions', 'notoptions', self::OPTION, self::TOGGLE_FAILURES] as $name) {
                wp_cache_delete($name, 'options');
            }
            return $write();
        } finally {
            $this->lockDepth--;
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $key));
        }
    }

    /**
     * Pure: the list to store. Known modules come from $ids; unknown ones stay as they were stored.
     *
     * @param mixed    $stored the option's current value
     * @param string[] $ids    enabled ids requested for the known modules
     * @param string[] $known  ids of the modules in this build
     * @return string[]
     */
    public static function mergeEnabled($stored, array $ids, array $known): array
    {
        $stored = is_array($stored) ? array_values(array_filter(array_map('strval', $stored))) : [];
        $kept = array_diff($stored, $known);
        return array_values(array_unique(array_merge(array_intersect(array_map('strval', $ids), $known), $kept)));
    }

    /**
     * Switch one module on or off against the freshly stored list, under the module-list lock, so two
     * toggles sent at the same time each change only their own module. Switching on also switches on
     * the modules it needs. With $install (the dashboard), each module being switched on is installed
     * and its tables verified (Installer::install()) before its id is saved, so a module whose setup
     * failed stays off and is never booted against missing tables.
     *
     * @return string[] enabled module ids after the change
     * @throws \DomainException When the module is unknown, paused by a conflicting plugin or its setup failed (message for the owner).
     * @throws \RuntimeException When the list is busy or could not be saved.
     */
    public function setModuleEnabled(string $id, bool $on, bool $install = false): array
    {
        if (!$this->get($id)) {
            throw new \DomainException(__('Unknown module.', 'stackless-lite-edd'));
        }
        return $this->withLock(function () use ($id, $on, $install): array {
            $stored = get_option(self::OPTION, null);
            $ids = is_array($stored) ? array_values(array_filter(array_map('strval', $stored))) : $this->enabledIds();
            $failures = get_option(self::TOGGLE_FAILURES, []);
            $failures = is_array($failures) ? $failures : [];
            $adding = [];
            if ($on) {
                $adding = array_values(array_diff(self::withDependencies($id, $this->dependencyMap()), $ids));
                if ($install) {
                    foreach ($adding as $addId) {
                        $this->validateActivation($addId);
                    }
                    // Dependencies first (withDependencies lists the module before what it needs), so a
                    // module never installs against a missing dependency's tables.
                    foreach (array_reverse($adding) as $addId) {
                        $module = $this->get($addId);
                        if (!$module) {
                            continue;
                        }
                        try {
                            Installer::install($module);
                        } catch (\Throwable $error) {
                            $failures[$addId] = true;
                            update_option(self::TOGGLE_FAILURES, $failures, false);
                            Logger::log($addId, 'Install failed: ' . $error->getMessage(), 'error');
                            throw new \DomainException(self::setupError($module->title()));
                        }
                    }
                }
                if ($install && $adding) {
                    // A module may change the list while it installs (White label switches itself on):
                    // merge into what is stored now, not what was read before installing.
                    wp_cache_delete(self::OPTION, 'options');
                    wp_cache_delete('alloptions', 'options');
                    $stored = get_option(self::OPTION, null);
                    $ids = is_array($stored) ? array_values(array_filter(array_map('strval', $stored))) : $ids;
                }
                $ids = array_values(array_unique(array_merge($ids, $adding, [$id])));
            } else {
                $ids = array_values(array_diff($ids, [$id]));
            }
            $this->saveList(self::mergeEnabled($stored, $ids, array_keys($this->modules)));
            $cleared = array_intersect_key($failures, array_flip(array_merge($adding, [$id])));
            if ($on && $cleared) {
                update_option(self::TOGGLE_FAILURES, array_diff_key($failures, $cleared), false);
            }
            return array_values(array_intersect($ids, array_keys($this->modules)));
        });
    }

    /** Refuses a module a conflicting plugin pauses, before anything is installed or saved. */
    private function validateActivation(string $id): void
    {
        $module = $this->get($id);
        if (!$module) {
            throw new \DomainException(__('Unknown module.', 'stackless-lite-edd'));
        }
        /** This filter is documented in bootOne(). */
        $conflicts = (array) apply_filters('stackless_edd_module_conflicts', $module->conflicts(), $id);
        $conflict = ConflictGuard::firstActive($conflicts);
        if ($conflict !== null) {
            /* translators: %s: plugin name */
            throw new \DomainException(sprintf(__('Paused because %s is active and does the same job.', 'stackless-lite-edd'), $conflict));
        }
    }

    private static function setupError(string $title): string
    {
        /* translators: %s: module title */
        return sprintf(__('Setup of %s failed, so it stays off. See Downloads → Tools → Debug Log (stackless-edd-*), then switch it on again to retry.', 'stackless-lite-edd'), $title);
    }

    /** Why a switched-off module could not be switched on last time, or null. */
    public function setupFailure(string $id): ?string
    {
        $failures = get_option(self::TOGGLE_FAILURES, []);
        $module = $this->get($id);
        return $module && is_array($failures) && !empty($failures[$id]) ? self::setupError($module->title()) : null;
    }

    /** @return array<string, string[]> module id => ids of the modules it needs */
    public function dependencyMap(): array
    {
        return array_map(static function (Module $module): array {
            return $module->dependencies();
        }, $this->modules);
    }

    /**
     * Pure: a module and every module it needs, directly or through another one.
     *
     * @param array<string, string[]> $map module id => ids of the modules it needs
     * @return string[]
     */
    public static function withDependencies(string $id, array $map): array
    {
        $ids = [];
        $queue = [$id];
        while ($queue) {
            $next = array_shift($queue);
            if (in_array($next, $ids, true)) {
                continue;
            }
            $ids[] = $next;
            foreach ($map[$next] ?? [] as $dep) {
                $queue[] = (string) $dep;
            }
        }
        return $ids;
    }

    /** "Needs the … module enabled." for a switched-on module whose dependency is off, else null. */
    public function dependencyNote(string $id, array $enabled): ?string
    {
        $module = $this->modules[$id] ?? null;
        if (!$module || !in_array($id, $enabled, true)) {
            return null;
        }
        foreach ($module->dependencies() as $dep) {
            if (!in_array($dep, $enabled, true)) {
                $title = isset($this->modules[$dep]) ? $this->modules[$dep]->title() : $dep;
                /* translators: %s: module title */
                return sprintf(__('Needs the %s module enabled.', 'stackless-lite-edd'), $title);
            }
        }
        return null;
    }

    public function blockedReason(string $id): ?string
    {
        return $this->blocked[$id] ?? null;
    }

    public function bootEnabled(): void
    {
        $enabled = $this->enabledIds();
        foreach ($enabled as $id) {
            $this->bootOne($id, $enabled, []);
        }
    }

    private function bootOne(string $id, array $enabled, array $stack): bool
    {
        if (isset($this->booted[$id])) {
            return $this->booted[$id];
        }
        $module = $this->modules[$id] ?? null;
        if (!$module || in_array($id, $stack, true)) {
            return false;
        }

        /**
         * Plugins that do this module's job; any active one pauses the module. 2.0.0: the EDD Recurring
         * migrator lets Subscriptions run beside EDD Recurring while EDD Recurring still renews
         * subscriptions it was told to leave there.
         *
         * @param array<string,string> $plugins basename => name
         * @param string $module_id
         */
        $conflicts = (array) apply_filters('stackless_edd_module_conflicts', $module->conflicts(), $id);
        $conflict = ConflictGuard::firstActive($conflicts);
        if ($conflict !== null) {
            /* translators: %s: plugin name */
            $this->blocked[$id] = sprintf(__('Paused because %s is active and does the same job.', 'stackless-lite-edd'), $conflict);
            return $this->booted[$id] = false;
        }

        foreach ($module->dependencies() as $dep) {
            if (!in_array($dep, $enabled, true) || !$this->bootOne($dep, $enabled, array_merge($stack, [$id]))) {
                $title = isset($this->modules[$dep]) ? $this->modules[$dep]->title() : $dep;
                /* translators: %s: module title */
                $this->blocked[$id] = sprintf(__('Needs the %s module enabled.', 'stackless-lite-edd'), $title);
                return $this->booted[$id] = false;
            }
        }

        try {
            $module->boot();
        } catch (\Throwable $e) {
            Logger::log($id, 'Boot failed: ' . $e->getMessage(), 'error');
            $this->blocked[$id] = __('Failed to start. See Downloads → Tools → Debug Log (stackless-edd-*).', 'stackless-lite-edd');
            return $this->booted[$id] = false;
        }
        return $this->booted[$id] = true;
    }
}
