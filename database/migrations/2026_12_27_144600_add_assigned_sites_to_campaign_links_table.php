<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('campaign_links', function (Blueprint $table) {
            $table->jsonb('assigned_sites')->default('[]');
        });

        DB::statement('
            CREATE INDEX campaign_links_assigned_sites_gin
            ON campaign_links
            USING GIN (assigned_sites jsonb_path_ops)
        ');

        if (Schema::hasTable('campaign_site_links')) {
            $this->backfillAssignedSites();
            Schema::dropIfExists('campaign_site_links');
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::create('campaign_site_links', function (Blueprint $table) {
            $table->bigInteger('id')
                ->generatedAs()
                ->always()
                ->primary();

            $table->foreignId('campaign_id');
            $table->foreignId('campaign_site_id');
            $table->foreignId('campaign_link_id');
            $table->foreignId('campaign_domain_id');
            $table->foreignId('user_id');

            $table->integer('position');
            $table->integer('chunk_id');

            $table->timestampTz('created_at')
                ->useCurrent()
                ->nullable(false);

            $table->timestampTz('updated_at')
                ->useCurrent()
                ->nullable(false);

            $table->foreign('campaign_id', 'fk_campaign_site_links_campaign')
                ->references('id')
                ->on('campaigns')
                ->cascadeOnDelete();

            $table->foreign('campaign_site_id', 'fk_campaign_site_links_site')
                ->references('id')
                ->on('campaign_sites')
                ->cascadeOnDelete();

            $table->foreign('campaign_link_id', 'fk_campaign_site_links_link')
                ->references('id')
                ->on('campaign_links')
                ->cascadeOnDelete();

            $table->foreign('campaign_domain_id', 'fk_campaign_site_links_domain')
                ->references('id')
                ->on('campaign_domains')
                ->restrictOnDelete();

            $table->foreign('user_id', 'fk_campaign_site_links_user')
                ->references('id')
                ->on('users')
                ->restrictOnDelete();

            $table->unique(
                ['campaign_site_id', 'campaign_link_id'],
                'uq_campaign_site_link'
            );
        });

        DB::statement('
            ALTER TABLE campaign_site_links
            ADD CONSTRAINT chk_campaign_site_links_position
            CHECK (position > 0)
        ');

        DB::statement('
            ALTER TABLE campaign_site_links
            ADD CONSTRAINT chk_campaign_site_links_chunk_id
            CHECK (chunk_id > 0)
        ');

        $this->restoreCampaignSiteLinks();

        DB::statement('DROP INDEX IF EXISTS campaign_links_assigned_sites_gin');

        Schema::table('campaign_links', function (Blueprint $table) {
            $table->dropColumn('assigned_sites');
        });
    }

    private function backfillAssignedSites(): void
    {
        /** @var array<int, list<array{site_id: int, position: int, chunk_id: int}>> $grouped */
        $grouped = [];

        DB::table('campaign_site_links')
            ->orderBy('id')
            ->chunk(500, function ($rows) use (&$grouped): void {
                foreach ($rows as $row) {
                    $linkId = (int) $row->campaign_link_id;
                    $grouped[$linkId][] = [
                        'site_id' => (int) $row->campaign_site_id,
                        'position' => (int) $row->position,
                        'chunk_id' => (int) $row->chunk_id,
                    ];
                }
            });

        foreach ($grouped as $linkId => $assignedSites) {
            DB::table('campaign_links')
                ->where('id', $linkId)
                ->update([
                    'assigned_sites' => json_encode($assignedSites, JSON_THROW_ON_ERROR),
                ]);
        }
    }

    private function restoreCampaignSiteLinks(): void
    {
        $now = now();

        DB::table('campaign_links')
            ->orderBy('id')
            ->chunk(200, function ($links) use ($now): void {
                $rows = [];

                foreach ($links as $link) {
                    $assignedSites = json_decode((string) $link->assigned_sites, true);

                    if (! is_array($assignedSites)) {
                        continue;
                    }

                    foreach ($assignedSites as $entry) {
                        if (! is_array($entry) || ! isset($entry['site_id'], $entry['position'], $entry['chunk_id'])) {
                            continue;
                        }

                        $site = DB::table('campaign_sites')
                            ->where('id', (int) $entry['site_id'])
                            ->first(['id', 'campaign_id', 'campaign_domain_id', 'user_id']);

                        if ($site === null) {
                            continue;
                        }

                        $rows[] = [
                            'campaign_id' => (int) $link->campaign_id,
                            'campaign_site_id' => (int) $site->id,
                            'campaign_link_id' => (int) $link->id,
                            'campaign_domain_id' => (int) $site->campaign_domain_id,
                            'user_id' => (int) $link->user_id,
                            'position' => (int) $entry['position'],
                            'chunk_id' => (int) $entry['chunk_id'],
                            'created_at' => $now,
                            'updated_at' => $now,
                        ];
                    }
                }

                foreach (array_chunk($rows, 500) as $chunk) {
                    DB::table('campaign_site_links')->insert($chunk);
                }
            });
    }
};
