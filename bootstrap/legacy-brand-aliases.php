<?php

// Brand rename 2026-11-29 (SolaStock->SolaInv, SolaHR->SolaStaff, SolaProjects->SolaProj).
// Lazily maps pre-rename class names to the renamed classes so cached config, route caches,
// serialized payloads and runbook commands (e.g. db:seed --class=...) that still name the old class keep working.
spl_autoload_register(static function (string $class): void {
    static $map = [
        'App\Services\Integration\\SolaStockJournalContract' => 'App\Services\Integration\\SolaInvJournalContract',
        'App\Services\Integration\\SolaStockJournalContractBuilder' => 'App\Services\Integration\\SolaInvJournalContractBuilder',
    ];
    if (isset($map[$class]) && class_exists($map[$class])) {
        class_alias($map[$class], $class);
    }
});
