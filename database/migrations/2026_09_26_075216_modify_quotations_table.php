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
        // 1. Drop the foreign key only if it actually exists in MySQL
        if ($this->hasForeignIndex('quotations', 'quotations_job_ticket_id_foreign')) {
            Schema::table('quotations', function (Blueprint $table) {
                $table->dropForeign(['job_ticket_id']);
            });
        }

        // 2. Safely modify the column type and add the new foreign key constraint
        Schema::table('quotations', function (Blueprint $table) {
            $table->unsignedBigInteger('job_ticket_id')->nullable()->change();
            
            $table->foreign('job_ticket_id')
                ->references('id')
                ->on('job_tickets')
                ->nullOnDelete();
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
            $table->unsignedBigInteger('job_ticket_id')->nullable(false)->change();
            
            $table->foreign('job_ticket_id')
                ->references('id')
                ->on('job_tickets')
                ->cascadeOnDelete();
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