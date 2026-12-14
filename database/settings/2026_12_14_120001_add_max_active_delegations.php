<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    /**
     * How many delegations one person may have running (or waiting to
     * start) at the same time.
     */
    public function up(): void
    {
        $this->migrator->add('general.max_active_delegations', 2);
    }
};
