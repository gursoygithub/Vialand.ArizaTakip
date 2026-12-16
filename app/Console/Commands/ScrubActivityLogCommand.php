<?php

namespace App\Console\Commands;

use App\Models\Employee;
use App\Models\User;
use App\Support\ActivityLogPrivacy;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Takes TC numbers, password hashes and noise fields out of the change
 * history written before the models left them out, and drops update
 * records left with nothing in them. Safe to run again: a clean history is
 * not touched. With --dry-run it only counts.
 */
class ScrubActivityLogCommand extends Command
{
    protected $signature = 'activitylog:scrub {--dry-run : Yalnızca sayar, hiçbir şeyi değiştirmez}';

    protected $description = 'İşlem geçmişinden TC, parola özeti ve gereksiz İK alanlarını temizler';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $counts = ['scanned' => 0, 'tc_no' => 0, 'password' => 0, 'remember_token' => 0, 'cleaned' => 0, 'deleted' => 0];

        foreach ([Employee::class, User::class] as $model) {
            $excluded = ActivityLogPrivacy::excluded($model);

            DB::table('activity_log')
                ->where('subject_type', $model)
                ->orderBy('id')
                ->chunkById(500, function ($rows) use ($excluded, $dryRun, &$counts): void {
                    foreach ($rows as $row) {
                        $counts['scanned']++;
                        $properties = json_decode((string) $row->properties, true);

                        if (! is_array($properties)) {
                            continue;
                        }

                        $changed = false;

                        foreach (['attributes', 'old'] as $part) {
                            if (! is_array($properties[$part] ?? null)) {
                                continue;
                            }

                            foreach (ActivityLogPrivacy::SENSITIVE as $field) {
                                if ($part === 'attributes' && array_key_exists($field, $properties[$part])) {
                                    $counts[$field]++;
                                }
                            }

                            $kept = array_diff_key($properties[$part], array_flip($excluded));
                            $changed = $changed || count($kept) !== count($properties[$part]);
                            $properties[$part] = $kept;
                        }

                        if (! $changed) {
                            continue;
                        }

                        $empty = ($properties['attributes'] ?? []) === [] && ($properties['old'] ?? []) === [];

                        if ($empty && $row->event === 'updated') {
                            $counts['deleted']++;
                            $dryRun || DB::table('activity_log')->where('id', $row->id)->delete();

                            continue;
                        }

                        $counts['cleaned']++;
                        $dryRun || DB::table('activity_log')->where('id', $row->id)->update(['properties' => json_encode($properties, JSON_UNESCAPED_UNICODE)]);
                    }
                });
        }

        $this->components->twoColumnDetail('Taranan kayıt (personel ve kullanıcı)', number_format($counts['scanned'], 0, ',', '.'));
        $this->components->twoColumnDetail('TC içeren', number_format($counts['tc_no'], 0, ',', '.'));
        $this->components->twoColumnDetail('Parola özeti içeren', number_format($counts['password'], 0, ',', '.'));
        $this->components->twoColumnDetail('Oturum anahtarı içeren', number_format($counts['remember_token'], 0, ',', '.'));
        $this->components->twoColumnDetail($dryRun ? 'Temizlenecek' : 'Temizlenen', number_format($counts['cleaned'], 0, ',', '.'));
        $this->components->twoColumnDetail($dryRun ? 'Boş kalıp silinecek' : 'Boş kalıp silinen', number_format($counts['deleted'], 0, ',', '.'));

        if ($dryRun) {
            $this->components->info('Deneme: hiçbir şey değiştirilmedi.');
        }

        return self::SUCCESS;
    }
}
