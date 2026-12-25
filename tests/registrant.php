<?php

declare(strict_types=1);

/**
 * A registrant built from closures, as a host would register its own tables.
 *
 * @param  (Closure(FancyCompliance\DataRights\SubjectKeys, FancyCompliance\DataRights\ExportWriter): void)|null  $export
 * @param  (Closure(FancyCompliance\DataRights\SubjectKeys, FancyCompliance\DataRights\ErasurePlan): void)|null  $erase
 */
function registrant(string $key, ?Closure $export = null, ?Closure $erase = null, int $holds = 0): FancyCompliance\DataRights\DataRegistrant
{
    return new class($key, $export, $erase, $holds) implements FancyCompliance\DataRights\DataRegistrant
    {
        public function __construct(private string $name, private ?Closure $exporter, private ?Closure $eraser, private int $held) {}

        public function key(): string
        {
            return $this->name;
        }

        public function version(): string
        {
            return '9.9.9';
        }

        public function export(FancyCompliance\DataRights\SubjectKeys $keys, FancyCompliance\DataRights\ExportWriter $writer): void
        {
            if ($this->exporter !== null) {
                ($this->exporter)($keys, $writer);
            }
        }

        public function erase(FancyCompliance\DataRights\SubjectKeys $keys, FancyCompliance\DataRights\ErasurePlan $plan): void
        {
            if ($this->eraser !== null) {
                ($this->eraser)($keys, $plan);
            }
        }

        public function holds(FancyCompliance\DataRights\SubjectKeys $keys): int
        {
            return $this->held;
        }
    };
}
