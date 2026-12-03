<?php

namespace App\Console\Commands;

use App\Facades\Tenancy;
use App\Models\Account;
use App\Models\AiUsageRecord;
use App\Services\Knowledge\Ai\AiGateway;
use App\Services\Knowledge\Ai\Replay\ReplayAgents;
use App\Services\Knowledge\Ai\Replay\ReplayComparison;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Laravel\Ai\Contracts\Agent;
use Throwable;

/**
 * Before a step moves to another model, another provider, less thinking or a
 * rewritten prompt: run the calls that were kept again that way, and see what
 * it does to the outcome, the tokens and the time. The kept answer is what the
 * new one is held against; --noise runs each call once more as it is set now,
 * to show how much two answers differ when nothing changed.
 *
 * It calls the provider for real, with what was sent before (kept for
 * knowledge.ai_log.payload_retention_days), and changes nothing in the
 * knowledge base. The calls are recorded under "replay:<step>".
 */
#[Signature('knowledge:replay
    {step : The step to replay, e.g. mail_classify, summary, fact_conflicts}
    {--agent= : Only calls of this agent, e.g. SectionEnricher}
    {--account= : Only this account id}
    {--limit=20 : The latest so many calls}
    {--model= : Replay with this model}
    {--provider= : Replay with this provider (config/ai.php), e.g. ollama}
    {--effort= : Replay with this reasoning effort (low, medium, high)}
    {--noise : Also replay with nothing changed, as the yardstick}
    {--same=0.8 : From this similarity two listed items (facts, statements) count as the same}')]
#[Description('Replay kept AI calls with another model, provider or effort and compare the outcome')]
class ReplayKnowledgeAi extends Command
{
    public function handle(AiGateway $ai, ReplayAgents $agents): int
    {
        $step = (string) $this->argument('step');
        $changed = array_filter([
            'model' => $this->option('model'),
            'provider' => $this->option('provider'),
            'effort' => $this->option('effort'),
        ], fn (mixed $value): bool => is_string($value) && $value !== '');

        $runs = [...($this->option('noise') || $changed === [] ? ['as it is' => []] : []), ...($changed === [] ? [] : ['changed' => $changed])];

        /** @var array<string, array{calls: int, failed: int, labels: int, labels_equal: int, texts: list<float>, items: int, items_found: int, items_after: int, input: int, output: int, ms: int, input_before: int, output_before: int, ms_before: int}> $totals */
        $totals = [];
        $rows = [];
        $accounts = Account::query()->when($this->option('account'), fn ($query, $id) => $query->whereKey((int) $id))->get();

        foreach ($accounts as $account) {
            Tenancy::for($account, function () use ($ai, $agents, $step, $runs, &$totals, &$rows): void {
                $compare = new ReplayComparison(
                    fn (array $texts): array => $ai->replaying(fn (): array => $ai->embed($texts, 'compare')),
                    (float) $this->option('same'),
                );

                $records = AiUsageRecord::query()
                    ->with('payload')
                    ->where('step', $step)
                    ->where('status', AiUsageRecord::SUCCEEDED)
                    ->when($this->option('agent'), fn ($query, $agent) => $query->where('agent', $agent))
                    ->whereHas('payload', fn ($query) => $query->whereNotNull('input')->whereNotNull('output')->whereNull('attachments'))
                    ->latest('id')
                    ->limit(max(1, (int) $this->option('limit')))
                    ->get();

                foreach ($records as $record) {
                    $payload = $record->payload;
                    $made = $payload === null ? null : $agents->for((string) $record->agent, $payload->instructions);
                    $before = json_decode((string) $payload?->output, true);

                    if ($payload === null || $made === null || ! is_array($before)) {
                        continue;
                    }

                    foreach ($runs as $name => $settings) {
                        $totals[$name] ??= ['calls' => 0, 'failed' => 0, 'labels' => 0, 'labels_equal' => 0, 'texts' => [], 'items' => 0, 'items_found' => 0, 'items_after' => 0, 'input' => 0, 'output' => 0, 'ms' => 0, 'input_before' => 0, 'output_before' => 0, 'ms_before' => 0];

                        try {
                            $after = $this->replay($ai, $made['agent'], (string) $payload->input, $step, $settings);
                        } catch (Throwable $e) {
                            $totals[$name]['failed']++;
                            $rows[] = [$record->id, $record->agent, $name, 'failed: '.mb_substr($e->getMessage(), 0, 60), '', '', '', ''];

                            continue;
                        }

                        $usage = AiUsageRecord::query()->where('step', 'replay:'.$step)->latest('id')->first();
                        $tally = $compare->compare($before, $after);
                        $total = &$totals[$name];

                        $total['calls']++;
                        $total['texts'] = [...$total['texts'], ...$tally['texts']];

                        foreach (['labels', 'labels_equal', 'items', 'items_found', 'items_after'] as $key) {
                            $total[$key] += $tally[$key];
                        }

                        $total['input'] += (int) $usage?->input_tokens;
                        $total['output'] += (int) $usage?->output_tokens;
                        $total['ms'] += (int) $usage?->latency_ms;
                        $total['input_before'] += $record->input_tokens;
                        $total['output_before'] += $record->output_tokens;
                        $total['ms_before'] += (int) $record->latency_ms;
                        unset($total);

                        $rows[] = [
                            $record->id,
                            $record->agent.($made['same_instructions'] ? '' : ' (prompt changed)'),
                            $name,
                            $this->share($tally['labels_equal'], $tally['labels']),
                            $tally['texts'] === [] ? '–' : number_format(array_sum($tally['texts']) / count($tally['texts']), 2),
                            $tally['items'] === 0 && $tally['items_after'] === 0 ? '–' : "{$tally['items_found']}/{$tally['items']} (now {$tally['items_after']})",
                            "{$record->output_tokens} → ".(int) $usage?->output_tokens,
                            (int) $record->latency_ms.' → '.(int) $usage?->latency_ms,
                        ];
                    }
                }
            });
        }

        if ($rows === []) {
            $this->components->warn("No kept calls of step [{$step}] to replay. Payloads are kept for ".config('knowledge.ai_log.payload_retention_days').' days.');

            return self::SUCCESS;
        }

        $this->table(['Call', 'Agent', 'Run', 'Labels equal', 'Text likeness', 'Items found again', 'Output tokens', 'Time (ms)'], $rows);

        $this->table(['Run', 'Calls', 'Failed', 'Labels equal', 'Text likeness', 'Items found again', 'Items then → now', 'Input tokens', 'Output tokens', 'Time'], array_map(
            fn (string $name, array $total): array => [
                $name.($name === 'changed' ? ' ('.implode(', ', array_map(fn (string $key, string $value): string => "{$key}={$value}", array_keys($changed), $changed)).')' : ''),
                $total['calls'],
                $total['failed'],
                $this->share($total['labels_equal'], $total['labels']),
                $total['texts'] === [] ? '–' : number_format(array_sum($total['texts']) / count($total['texts']), 2),
                $this->share($total['items_found'], $total['items']),
                "{$total['items']} → {$total['items_after']}",
                number_format($total['input_before']).' → '.number_format($total['input']),
                number_format($total['output_before']).' → '.number_format($total['output']),
                number_format($total['ms_before'] / 1000, 1).'s → '.number_format($total['ms'] / 1000, 1).'s',
            ],
            array_keys($totals),
            $totals,
        ));

        $this->components->info('Held against the kept answers. Two answers to the same prompt never agree fully: run with --noise to see how far apart they are when nothing changed.');

        return self::SUCCESS;
    }

    /**
     * @param  array<string, string>  $settings
     * @return array<string, mixed>
     */
    private function replay(AiGateway $ai, object $agent, string $input, string $step, array $settings): array
    {
        $keys = [
            'model' => "knowledge.llm.models.{$step}",
            'provider' => "knowledge.llm.providers.{$step}",
            'effort' => 'knowledge.llm.effort.'.class_basename($agent),
        ];

        $kept = array_map(fn (string $key): mixed => config($key), $keys);

        foreach ($settings as $name => $value) {
            config([$keys[$name] => $value]);
        }

        try {
            /** @var Agent $agent */
            return $ai->replaying(fn (): array => $ai->structured($agent, $input, $step));
        } finally {
            foreach ($keys as $name => $key) {
                config([$key => $kept[$name]]);
            }
        }
    }

    private function share(int $part, int $whole): string
    {
        return $whole === 0 ? '–' : "{$part}/{$whole} (".number_format(100 * $part / $whole).'%)';
    }
}
