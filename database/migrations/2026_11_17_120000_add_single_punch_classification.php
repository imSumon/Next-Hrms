<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ATT-CALC-LOGIC-03 (Stage 1): schema for company-scoped single-punch
 * classification (decisions D1-D5).
 *
 * - attendance_policies.single_punch_rule: 'treat_as_in' (default; the
 *   existing behaviour, where a lone punch is the arrival) or
 *   'by_shift_position'. Every existing company keeps 'treat_as_in'.
 * - attendance_day_result_versions.unclassified_event_id: the lone punch of a
 *   working day that could not be classified (middle third, D3). It is kept
 *   as evidence and is never also a selected in or out punch.
 * - attendance_day_result_versions.single_punch_basis: how the side of a lone
 *   punch was decided. NULL for every existing version and for any day that
 *   is not a single-punch day under 'by_shift_position'.
 *
 * Additive only: no backfill, no row rewrite; existing versions keep NULL in
 * both new columns, which is exactly what the default rule produces. The
 * company-scoped foreign key follows the existing selected-punch keys.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
SET LOCAL lock_timeout = '5s';
SET LOCAL statement_timeout = '60s';

ALTER TABLE attendance_policies
    ADD COLUMN single_punch_rule text NOT NULL DEFAULT 'treat_as_in',
    ADD CONSTRAINT attendance_policies_single_punch_rule_chk
        CHECK (single_punch_rule IN ('treat_as_in', 'by_shift_position'));

ALTER TABLE attendance_day_result_versions
    ADD COLUMN unclassified_event_id text NULL,
    ADD COLUMN single_punch_basis text NULL,
    ADD CONSTRAINT attendance_day_result_versions_unclassified_fkey
        FOREIGN KEY (company_id, unclassified_event_id) REFERENCES punch_events (company_id, id),
    ADD CONSTRAINT attendance_day_result_versions_single_punch_basis_chk
        CHECK (single_punch_basis IS NULL OR single_punch_basis IN ('position_in', 'position_out', 'unclassified', 'out_by_approved_in', 'in_by_approved_out')),
    -- An unclassified punch and the 'unclassified' basis always come together.
    ADD CONSTRAINT attendance_day_result_versions_unclassified_basis_chk
        CHECK ((single_punch_basis IS NOT DISTINCT FROM 'unclassified') = (unclassified_event_id IS NOT NULL)),
    -- An unresolved punch is never also used as a side, and the day stays incomplete.
    ADD CONSTRAINT attendance_day_result_versions_unclassified_unused_chk
        CHECK (unclassified_event_id IS NULL OR (selected_in_event_id IS NULL AND selected_out_event_id IS NULL AND incomplete)),
    -- Each basis matches the side it decided; a side taken from an approved request names that request.
    ADD CONSTRAINT attendance_day_result_versions_single_punch_sides_chk
        CHECK (
            single_punch_basis IS NULL
            OR single_punch_basis = 'unclassified'
            OR (single_punch_basis = 'position_in' AND selected_in_event_id IS NOT NULL AND selected_out_event_id IS NULL)
            OR (single_punch_basis = 'position_out' AND selected_out_event_id IS NOT NULL AND selected_in_event_id IS NULL)
            OR (single_punch_basis = 'out_by_approved_in' AND selected_out_event_id IS NOT NULL AND selected_in_event_id IS NULL AND override_in_request_id IS NOT NULL)
            OR (single_punch_basis = 'in_by_approved_out' AND selected_in_event_id IS NOT NULL AND selected_out_event_id IS NULL AND override_out_request_id IS NOT NULL)
        );
SQL);
    }

    public function down(): void
    {
        // Result versions are immutable evidence; dropping these columns would
        // silently destroy how a lone punch was classified.
        throw new RuntimeException('Single-punch classification schema is retained. Rollback is not authorized; use a reviewed forward migration.');
    }
};
