<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Normalise existing numbers to 09XXXXXXXXX (blank -> NULL).
        DB::table('users')
            ->whereNotNull('phone_number')
            ->orderBy('id')
            ->chunkById(500, function ($users) {
                foreach ($users as $user) {
                    $cleaned = preg_replace('/[\s\-().]/', '', (string) $user->phone_number);

                    if (preg_match('/^(?:\+?63|0)?(9\d{9})$/', $cleaned, $m)) {
                        $normalized = '0' . $m[1];
                    } else {
                        $normalized = trim((string) $user->phone_number) === '' ? null : trim($user->phone_number);
                    }

                    if ($normalized !== $user->phone_number) {
                        DB::table('users')->where('id', $user->id)->update(['phone_number' => $normalized]);
                    }
                }
            });

        // 2. A unique index cannot be created while duplicates exist. Stop with a readable list
        //    so they can be fixed by hand (two users sharing one number can't both log in with it).
        $duplicates = DB::table('users')
            ->select('phone_number')
            ->whereNotNull('phone_number')
            ->groupBy('phone_number')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('phone_number');

        if ($duplicates->isNotEmpty()) {
            throw new RuntimeException(
                'Duplicate phone numbers found, fix these before migrating: ' . $duplicates->implode(', ')
            );
        }

        // 3. Unique login identifier. NULLs are allowed to repeat (no-account / imported operators).
        Schema::table('users', function (Blueprint $table) {
            $table->unique('phone_number');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['phone_number']);
        });
    }
};