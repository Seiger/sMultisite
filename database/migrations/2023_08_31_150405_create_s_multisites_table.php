<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Keep a default site for the Manager tree even before its public domain is known. */
class CreateSMultisitesTable extends Migration
{
    /**
     * Create the domain table and activate the default site only with a usable host.
     *
     * @return void
     */
    public function up()
    {
        Schema::create('s_multisites', function (Blueprint $table) {
            $table->id();
            $table->tinyInteger('active')->default(0)->index();
            $table->tinyInteger('hide_from_tree')->default(0)->index();
            $table->integer('resource')->unique();
            $table->string('key')->unique();
            $table->string('domain', 255)->index();
            $table->string('site_name', 255);
            $table->integer('site_start')->default(0);
            $table->integer('error_page')->default(0);
            $table->integer('unauthorized_page')->default(0);
            $table->string('site_color', 50)->default('#60a5fa');
            $table->timestamps();
        });

        // Console migrations have no HTTP_HOST, so fall back to the configured site URL.
        $domain = trim((string)($_SERVER['HTTP_HOST'] ?? ''));
        if ($domain === '') {
            $siteUrl = (string)evo()->getConfig('site_url', '');
            $domain = (string)(parse_url($siteUrl, PHP_URL_HOST) ?: '');
            // Console installs may expose "/" or a synthetic "http://localhost/".
            if ($domain === '' || strcasecmp($domain, 'localhost') === 0) {
                $configuredUrl = trim((string)env('EVO_SITE_URL', ''));
                $domain = preg_match('~^https?://[^/?#\s@]+(/[^?#\s]*)?$~i', $configuredUrl)
                    ? (string)parse_url($configuredUrl, PHP_URL_HOST)
                    : '';
            }
        }

        // Seed default domain
        $default = [
            'active' => (int)($domain !== ''),
            'resource' => 0,
            'key' => 'default',
            'domain' => $domain,
            'site_name' => evo()->getConfig('site_name', 'Default'),
            'site_start' => evo()->getConfig('site_start', 1),
            'error_page' => evo()->getConfig('error_page', 1),
            'unauthorized_page' => evo()->getConfig('unauthorized_page', 1),
        ];

        $item = new \Seiger\sMultisite\Models\sMultisite();
        foreach ($default as $key => $value) {
            $item->{$key} = $value;
        }
        $item->save();
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('s_multisites');
    }
}
