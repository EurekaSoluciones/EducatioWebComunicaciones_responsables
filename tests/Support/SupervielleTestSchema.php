<?php

namespace Tests\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;

// Isolated test fixture. Production migrations belong to the docentes module.
class SupervielleTestSchema
{
    public static function create(): void
    {
        if (! app()->environment('testing') || DB::getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            throw new LogicException('El esquema de prueba solo se permite en SQLite en memoria.');
        }
        Schema::create('web_supervielle_publications', function (Blueprint $table) {
            $table->uuid('attempt_id')->primary();
            $table->uuid('hash')->nullable()->unique();
            $table->string('client', 30);
            $table->string('agreement', 30);
            $table->string('student_id', 30);
            $table->decimal('amount', 12, 2);
            $table->date('due_date');
            $table->string('payment_url', 2048)->nullable();
            $table->dateTime('published_at')->nullable();
            $table->string('status', 10)->default('PENDIENTE');
            $table->string('payment_id', 30)->nullable();
            $table->unsignedSmallInteger('bank_status')->nullable();
            $table->unsignedSmallInteger('payment_method')->nullable();
            $table->decimal('paid_amount', 12, 2)->nullable();
            $table->dateTime('paid_at')->nullable();
            $table->dateTime('posted_at')->nullable();
            $table->boolean('needs_review')->default(false);
            $table->dateTime('last_checked_at')->nullable();
            $table->dateTime('last_successful_check_at')->nullable();
            $table->dateTime('next_check_at')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->timestamps();
            $table->unique(['client', 'agreement', 'payment_id']);
            $table->index(['status', 'next_check_at']);
        });
    }
}
