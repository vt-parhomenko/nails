<?php

namespace App\Modules\Tenants\Http\Controllers;

use App\Modules\Tenants\Support\PublishedLandings;
use Illuminate\Http\Response;

/**
 * GET /sitemap.xml (арх. 11.3, 11.7): опубліковані лендінги, які майстри дозволили індексувати, активних тенантів.
 * Кешується на edge (s-maxage), purge — після публікації лендінгу й зміни slug.
 */
final class SitemapController
{
    public function __invoke(PublishedLandings $landings): Response
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n".'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'."\n";

        foreach ($landings->all() as $landing) {
            $xml .= '  <url><loc>'.htmlspecialchars($landing['url'], ENT_XML1 | ENT_QUOTES, 'UTF-8').'</loc>'
                .'<lastmod>'.$landing['published_at']->utc()->toAtomString().'</lastmod></url>'."\n";
        }

        return response($xml.'</urlset>'."\n", 200, ['Content-Type' => 'application/xml; charset=UTF-8']);
    }
}
