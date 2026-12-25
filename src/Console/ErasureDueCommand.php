<?php

declare(strict_types=1);

namespace FancyCompliance\Console;

use FancyCompliance\DataRights\ErasureHeld;
use FancyCompliance\DataRights\ErasureService;
use FancyCompliance\DataRights\ExportService;
use FancyCompliance\DataRights\FailureCode;
use FancyCompliance\Models\ErasureRequest;
use FancyCompliance\Support\Reporter;
use Illuminate\Console\Command;
use Throwable;

/**
 * Executes every erasure request whose grace period has ended, and deletes
 * export files past their time to live. Schedule it
 * (`Schedule::command('fancy-compliance:erasure-due --retry')->hourly()`).
 *
 * `--retry` also resumes requests that stopped part-way (only the registrants
 * that did not finish); one that another worker is running now is left alone.
 * `--dry-run` lists what is due, with each registrant's row count, and changes
 * nothing.
 *
 * Exits non-zero while any request is unfinished, was held, or could not run,
 * and when an export file could not be deleted. One bad request does not stop
 * the others. Failures are printed as a class name, never as the message,
 * which can carry the person's data; the full one goes to your error reporter.
 */
final class ErasureDueCommand extends Command
{
    protected $signature = 'fancy-compliance:erasure-due
        {--dry-run : List the due requests and what each registrant holds; change nothing}
        {--retry : Also resume requests that stopped part-way}';

    protected $description = 'Execute the erasure requests whose grace period has ended, and delete expired export files';

    public function handle(ErasureService $erasure, ExportService $exports): int
    {
        if ((bool) $this->option('dry-run')) {
            return $this->dryRun($erasure, $exports);
        }

        $ok = $this->attempt('Export files', function () use ($exports): void {
            $files = $exports->expireFiles(false);
            if ($files > 0) {
                $this->line("Export files: deleted {$files} past their time to live");
            }
        });

        $run = $erasure->due();
        if ((bool) $this->option('retry')) {
            $run = [...$run, ...$erasure->unfinished()];
        }
        foreach ($run as $request) {
            $ok = $this->attempt($request->id, function () use ($erasure, $request): void {
                $result = $erasure->execute($request->id, force: $request->status !== ErasureRequest::PENDING);
                $blocked = $result?->status === ErasureRequest::PENDING;
                $this->line("{$request->id}: ".($result?->status ?? 'missing').($blocked ? ' (blocked by the host; it is asked again next run)' : ''));
                foreach ($result === null || in_array($result->status, [ErasureRequest::CANCELLED, ErasureRequest::CLOSED], true) ? [] : $erasure->missingRegistrants($result) as $key) {
                    $this->error("{$request->id}: [{$key}] is not registered any more, so its data was not erased. Register it again and run with --retry, or, if it is gone for good, close the request: php artisan fancy-compliance:erasure-close {$request->id} --reason=\"...\"");
                }
            }) && $ok;
        }

        $unfinished = $erasure->unfinished();
        if ($unfinished !== []) {
            $this->error(count($unfinished).' erasure request(s) are partially executed or stopped part-way. The failures are in fancy_compliance_erasures; fix them and run with --retry. One that can never finish is ended with fancy-compliance:erasure-close.');

            return self::FAILURE;
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }

    private function dryRun(ErasureService $erasure, ExportService $exports): int
    {
        $this->info('Dry run: nothing is changed.');
        $due = $erasure->due();
        $ok = true;
        foreach ($due as $request) {
            $this->line("{$request->id}: due ".$request->due_at->utc()->format('Y-m-d\TH:i:s\Z'));
            $ok = $this->attempt($request->id, function () use ($erasure, $request): void {
                foreach ($erasure->holdingsFor($request) as $key => $rows) {
                    $this->line("  {$key}: {$rows}");
                }
                foreach ($erasure->missingRegistrants($request) as $key) {
                    $this->error("  {$key}: not registered any more");
                }
            }) && $ok;
        }
        if ($due === []) {
            $this->line('Nothing is due.');
        }
        $files = $exports->expireFiles(true);
        if ($files > 0) {
            $this->line("Export files past their time to live: {$files}");
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }

    private function attempt(string $what, callable $do): bool
    {
        try {
            $do();

            return true;
        } catch (ErasureHeld $e) {
            $this->error("{$what}: not run. {$e->getMessage()}");
        } catch (Throwable $e) {
            Reporter::report($this->laravel, $e);
            $this->error("{$what}: FAILED: ".FailureCode::of($e));
        }

        return false;
    }
}
