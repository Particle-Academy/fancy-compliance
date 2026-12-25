<?php

declare(strict_types=1);

use FancyCompliance\DataRights\ExportService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Data rights (CC-fancy-0038 phases 3 and 4).
 *
 * - fancy_compliance_exports: export requests. The subject is a keyed hash;
 *   the subject itself is kept encrypted only until the export is built.
 * - fancy_compliance_erasure_requests: erasure requests and their state. The
 *   subject is kept encrypted only while the request may still run.
 * - fancy_compliance_erasures: the erasure audit trail. Append-only, and it
 *   names the subject only by its HMAC pseudonym (FANCY_COMPLIANCE_ERASURE_KEY).
 *
 * Every time is a dateTime, never a timestamp: MySQL before 8.0.2 and MariaDB
 * before 10.10 give a table's first timestamp column ON UPDATE
 * CURRENT_TIMESTAMP, which would rewrite it with every state change.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fancy_compliance_exports', function (Blueprint $table): void {
            $table->string('id', 32)->primary();
            $table->string('subject_hash', 64);
            // The subject hash while pending, null after. Unique: one pending export per subject.
            $table->string('active_key', 64)->nullable()->unique('fancy_compliance_exports_active');
            $table->mediumText('subject')->nullable();
            $table->string('format', 8);
            $table->string('status', 16);
            $table->string('path')->nullable();
            $table->unsignedBigInteger('bytes')->nullable();
            $table->string('error', 32)->nullable();
            $table->string('failed_registrant', 64)->nullable();
            $table->unsignedInteger('download_generation')->default(0);
            $table->dateTime('created_at');
            $table->dateTime('ready_at')->nullable();
            $table->dateTime('expires_at')->nullable();

            $table->index(['subject_hash', 'created_at'], 'fancy_compliance_exports_subject');
            $table->index(['status', 'expires_at'], 'fancy_compliance_exports_expiry');
        });

        Schema::create('fancy_compliance_erasure_requests', function (Blueprint $table): void {
            $table->string('id', 32)->primary();
            $table->string('pseudonym', 64);
            // The pseudonym until executed, cancelled or closed, null after. Unique: one unfinished request per subject.
            $table->string('active_key', 64)->nullable()->unique('fancy_compliance_erasure_requests_active');
            $table->mediumText('subject')->nullable();
            // Another keyed hash of the subject, under the app key: how the person, or a newer request,
            // finds one made under another erasure key. Null once cancelled or executed; a closed one
            // keeps it until an erasure of the person is executed.
            $table->string('subject_hash', 64)->nullable();
            // The newer request that replaced this one: it is held, never run.
            $table->string('superseded_by', 32)->nullable();
            $table->json('registrants');
            $table->string('status', 24);
            $table->json('results');
            $table->string('claim', 32)->nullable();
            $table->dateTime('claimed_at')->nullable();
            $table->dateTime('requested_at');
            $table->dateTime('due_at');
            $table->dateTime('cancelled_at')->nullable();
            $table->dateTime('executed_at')->nullable();
            $table->dateTime('closed_at')->nullable();

            $table->index(['pseudonym', 'requested_at'], 'fancy_compliance_erasure_requests_subject');
            $table->index(['status', 'due_at'], 'fancy_compliance_erasure_requests_due');
            $table->index('subject_hash', 'fancy_compliance_erasure_requests_open');
        });

        Schema::create('fancy_compliance_erasures', function (Blueprint $table): void {
            $table->id();
            $table->string('request_id', 32);
            $table->string('pseudonym', 64);
            $table->string('event', 32);
            $table->string('registrant', 64)->nullable();
            $table->string('registrant_version', 64)->nullable();
            $table->json('counts')->nullable();
            $table->text('error')->nullable();
            // Why an operator closed the request.
            $table->text('reason')->nullable();
            $table->dateTime('created_at');

            $table->index('request_id', 'fancy_compliance_erasures_request');
            $table->index('pseudonym', 'fancy_compliance_erasures_pseudonym');
        });
    }

    public function down(): void
    {
        // The table is the only list of the files, so they go first. This throws, and drops nothing, if one will not.
        if (Schema::hasTable('fancy_compliance_exports')) {
            app(ExportService::class)->purge();
        }
        Schema::dropIfExists('fancy_compliance_erasures');
        Schema::dropIfExists('fancy_compliance_erasure_requests');
        Schema::dropIfExists('fancy_compliance_exports');
    }
};
