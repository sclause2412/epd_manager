<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('password')->nullable()->change();
            $table->boolean('is_active')->default(true);
            $table->boolean('permission_admin')->default(false);
            $table->boolean('permission_create')->default(false);
            $table->boolean('permission_edit')->default(false);
            $table->boolean('permission_delete')->default(false);
            $table->boolean('permission_setup')->default(false);
            $table->boolean('render_failure_emails')->default(true);
            $table->boolean('google_only')->default(false);
            $table->timestamp('last_login_at')->nullable();
            $table->timestamp('deactivated_at')->nullable();
            $table->text('deactivation_reason')->nullable();
            $table->string('date_format')->nullable();
            $table->string('time_format')->nullable();
            $table->string('number_format')->nullable();
            $table->string('timezone')->default('Europe/Vienna');
            $table->string('week_start')->default('monday');
            $table->string('content_overview_mode')->nullable();
            $table->json('dashboard_widgets')->nullable();
            $table->json('notification_preferences')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('password')->nullable(false)->change();
            $table->dropColumn([
                'is_active',
                'permission_admin',
                'permission_create',
                'permission_edit',
                'permission_delete',
                'permission_setup',
                'render_failure_emails',
                'google_only',
                'last_login_at',
                'deactivated_at',
                'deactivation_reason',
                'date_format',
                'time_format',
                'number_format',
                'timezone',
                'week_start',
                'content_overview_mode',
                'dashboard_widgets',
                'notification_preferences',
            ]);
        });
    }
};
