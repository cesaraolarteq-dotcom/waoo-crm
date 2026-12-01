<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Owner 2026-12-01: custom parties — face painting can be turned off and extra team seats added. A custom party built on the Waoo package may not include face painting; the owner turns the team rule off for that party. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', function (Blueprint $t) {
            $t->boolean('no_face_paint')->default(false);
            // Owner 2026-12-01: corporate parties are custom; the owner adds team seats by hand (list of {id, skill}).
            $t->json('extra_team_seats')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('events', fn (Blueprint $t) => $t->dropColumn(['no_face_paint', 'extra_team_seats']));
    }
};
