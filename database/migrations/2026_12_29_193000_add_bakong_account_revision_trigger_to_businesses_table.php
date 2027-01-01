<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared('
            CREATE OR REPLACE FUNCTION increment_bakong_account_revision()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $$
            BEGIN
                IF NEW.bakong_account_id IS DISTINCT FROM OLD.bakong_account_id THEN
                    NEW.bakong_account_revision :=
                        OLD.bakong_account_revision + 1;
                END IF;

                RETURN NEW;
            END;
            $$;

            DROP TRIGGER IF EXISTS
                businesses_bakong_account_revision_trigger
                ON businesses;

            CREATE TRIGGER businesses_bakong_account_revision_trigger
            BEFORE UPDATE OF bakong_account_id
            ON businesses
            FOR EACH ROW
            EXECUTE FUNCTION increment_bakong_account_revision();
        ');
    }

    public function down(): void
    {
        DB::unprepared('
            DROP TRIGGER IF EXISTS
                businesses_bakong_account_revision_trigger
                ON businesses;

            DROP FUNCTION IF EXISTS
                increment_bakong_account_revision();
        ');
    }
};
