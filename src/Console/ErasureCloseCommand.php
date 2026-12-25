<?php

declare(strict_types=1);

namespace FancyCompliance\Console;

use FancyCompliance\DataRights\ErasureNotClosed;
use FancyCompliance\DataRights\ErasureService;
use Illuminate\Console\Command;

/**
 * Ends ONE erasure request that cannot finish: its erasure key or the app key
 * is lost, a registrant is gone for good, or a newer request replaced it. The
 * request becomes `closed`, never `executed`; nothing more is erased for it,
 * and the person can ask again. The reason goes into the audit trail.
 */
final class ErasureCloseCommand extends Command
{
    protected $signature = 'fancy-compliance:erasure-close
        {id : The request, as fancy-compliance:erasure-due prints it}
        {--reason= : Required. Why it cannot finish; kept in the audit trail, so do not name the person}';

    protected $description = 'Close one erasure request that can never finish. It erases nothing';

    public function handle(ErasureService $erasure): int
    {
        try {
            $request = $erasure->close((string) $this->argument('id'), (string) $this->option('reason'));
        } catch (ErasureNotClosed $e) {
            $this->error('Not closed. '.$e->getMessage());

            return self::FAILURE;
        }
        $this->line("{$request->id}: closed. It erased nothing more, and it is not reported as executed.");
        foreach ($request->registrants ?? [] as $key) {
            if (($request->results[$key]['status'] ?? null) !== 'done') {
                $this->warn("  [{$key}] was not erased.");
            }
        }

        return self::SUCCESS;
    }
}
