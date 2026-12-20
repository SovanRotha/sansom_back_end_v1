<?php

namespace App\Console\Commands;

use App\Models\Notification;
use App\Models\User;
use App\Services\FinanceAiService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class GenerateDailyAiInsights extends Command
{
    protected $signature = 'ai:insights:daily';

    protected $description = 'Analyze each user’s finances and send their daily AI recommendations.';

    public function handle(FinanceAiService $ai): int
    {
        $date = now('Asia/Phnom_Penh')->toDateString();
        $processed = 0;
        $skipped = 0;
        $failed = 0;

        User::query()->orderBy('id')->chunkById(25, function ($users) use ($ai, $date, &$processed, &$skipped, &$failed): void {
            foreach ($users as $user) {
                $eventKey = 'ai-daily:'.$user->id.':'.$date;
                $alreadySent = Notification::query()
                    ->where('user_id', $user->id)
                    ->where('type', 'ai_recommendation')
                    ->where('data->event_key', $eventKey)
                    ->exists();

                if ($alreadySent) {
                    $skipped++;
                    continue;
                }

                try {
                    $ai->generateInsights($user, $eventKey);
                    $processed++;
                } catch (Throwable $exception) {
                    $failed++;
                    Log::warning('Daily AI insight generation failed.', [
                        'user_id' => $user->id,
                        'exception' => $exception::class,
                    ]);
                }
            }
        });

        $this->info("Daily AI insights complete. Sent: {$processed}; already sent: {$skipped}; failed: {$failed}.");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
