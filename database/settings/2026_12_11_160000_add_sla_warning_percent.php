<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    /**
     * Share of the SLA time after which the "running out" warning goes out
     * and the request turns orange.
     */
    public function up(): void
    {
        $this->migrator->add('general.sla_warning_percent', 80);
    }
};
