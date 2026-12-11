<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if ($this->hasForeignIndex('quotations', 'quotations_job_ticket_id_foreign')) {
            Schema::table('quotations', function (Blueprint $table) {
                $table->dropForeign(['job_ticket_id']);
            });
        }

        Schema::table('quotations', function (Blueprint $table) {
            $table->foreign('job_ticket_id')
                ->references('id')
                ->on('job_tickets')
                ->cascadeOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if ($this->hasForeignIndex('quotations', 'quotations_job_ticket_id_foreign')) {
            Schema::table('quotations', function (Blueprint $table) {
                $table->dropForeign(['job_ticket_id']);
            });
        }

        Schema::table('quotations', function (Blueprint $table) {
            $table->foreign('job_ticket_id')
                ->references('id')
                ->on('job_tickets')
                ->nullOnDelete();
        });
    }

    /**
     * Driver-agnostic check (MySQL, SQLite, ...). Matches by constraint name;
     * on drivers that do not expose FK names (SQLite) it falls back to columns.
     */
    private function hasForeignIndex(string $table, string $constraintName, array $columns = ['job_ticket_id']): bool
    {
        foreach (Schema::getForeignKeys($table) as $foreignKey) {
            $name = $foreignKey['name'] ?? null;

            if ($name !== null ? $name === $constraintName : $foreignKey['columns'] === $columns) {
                return true;
            }
        }

        return false;
    }
};
