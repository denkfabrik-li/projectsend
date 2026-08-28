<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Whether this link's page offers to show the file in the browser as
     * well as hand it over.
     *
     * Per link rather than per installation, so the decision sits beside
     * the expiry date and the download limit it interacts with — and so
     * that no global switch changes what links already in circulation do.
     * False by default: a preview serves the whole file, and offering one
     * is a widening of the link only its creator can weigh.
     *
     * Mutually exclusive with max_downloads, enforced at creation: a
     * preview cannot be counted (see PublicShareController::previewUrlFor),
     * so on a limited link it would be a way around the limit.
     */
    public function up(): void
    {
        Schema::table('share_links', function (Blueprint $table) {
            $table->boolean('allow_preview')->default(false)->after('max_downloads');
        });
    }

    public function down(): void
    {
        Schema::table('share_links', function (Blueprint $table) {
            $table->dropColumn('allow_preview');
        });
    }
};
