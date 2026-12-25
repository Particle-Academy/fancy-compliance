<?php

declare(strict_types=1);

namespace FancyCompliance\DataRights\Registrants;

use FancyCompliance\DataRights\DataRegistrant;
use FancyCompliance\DataRights\DataSubject;
use FancyCompliance\DataRights\ErasurePlan;
use FancyCompliance\DataRights\ExportService;
use FancyCompliance\DataRights\ExportWriter;
use FancyCompliance\DataRights\MissingSubjectKey;
use FancyCompliance\DataRights\SubjectKeys;
use FancyCompliance\Models\DataExport;
use Illuminate\Contracts\Container\Container;

/**
 * This package's export records, `fancy-compliance.exports`. They are keyed by
 * the subject itself (a keyed hash of it), so this reads
 * {@see SubjectKeys::subject()}. Erasure deletes the records and their files.
 * An export writes nothing about earlier exports: they are the person's
 * requests, not their data.
 */
final class ExportRecordsRegistrant implements DataRegistrant
{
    public const KEY = 'fancy-compliance.exports';

    public function __construct(private readonly Container $app) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function version(): string
    {
        return PackageVersion::get();
    }

    public function export(SubjectKeys $keys, ExportWriter $writer): void {}

    public function erase(SubjectKeys $keys, ErasurePlan $plan): void
    {
        $plan->delete(DataExport::TABLE, $this->app->make(ExportService::class)->eraseFor($this->subject($keys)));
    }

    public function holds(SubjectKeys $keys): int
    {
        return $this->app->make(ExportService::class)->countFor($this->subject($keys));
    }

    private function subject(SubjectKeys $keys): DataSubject
    {
        return $keys->subject() ?? throw new MissingSubjectKey('These keys name no subject; resolve them with DataRights::keysFor().');
    }
}
