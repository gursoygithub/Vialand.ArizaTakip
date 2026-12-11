<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    /**
     * The success threshold was never used by any calculation. New: the
     * least share of the target time left after "Çözülmedi".
     */
    public function up(): void
    {
        $this->migrator->delete('general.sla_threshold');
        $this->migrator->add('general.resolution_grace_percent', 25);
    }

    public function down(): void
    {
        $this->migrator->delete('general.resolution_grace_percent');
        $this->migrator->add('general.sla_threshold', 80.0);
    }
};
