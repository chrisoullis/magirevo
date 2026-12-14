<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_meal_plan_share_snapshot_mutation() RETURNS trigger AS $$
            BEGIN
                IF ROW(NEW.meal_plan_id, NEW.created_by, NEW.week_start, NEW.locale, NEW.timezone,
                    NEW.snapshot_payload, NEW.schema_version, NEW.token_hash, NEW.expires_at, NEW.created_at)
                    IS DISTINCT FROM
                   ROW(OLD.meal_plan_id, OLD.created_by, OLD.week_start, OLD.locale, OLD.timezone,
                    OLD.snapshot_payload, OLD.schema_version, OLD.token_hash, OLD.expires_at, OLD.created_at) THEN
                    RAISE EXCEPTION 'Meal plan share snapshots are immutable';
                END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
            CREATE TRIGGER meal_plan_share_snapshot_immutable
                BEFORE UPDATE ON meal_plan_shares
                FOR EACH ROW EXECUTE FUNCTION prevent_meal_plan_share_snapshot_mutation();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS meal_plan_share_snapshot_immutable ON meal_plan_shares');
        DB::unprepared('DROP FUNCTION IF EXISTS prevent_meal_plan_share_snapshot_mutation()');
    }
};
