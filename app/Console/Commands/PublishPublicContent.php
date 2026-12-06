<?php

namespace App\Console\Commands;

use App\Services\PublicContentPublisher;
use Illuminate\Console\Command;
use RuntimeException;

class PublishPublicContent extends Command
{
    protected $signature = 'public-content:publish {--overwrite : Re-transfère les médias déjà présents dans R2}';

    protected $description = 'Transfère les images des produits actifs et publie le snapshot public dans R2';

    public function handle(PublicContentPublisher $publisher): int
    {
        if (! $publisher->isConfigured()) {
            $this->error('Configurez les identifiants Cloudflare R2 avant de publier le contenu.');

            return self::FAILURE;
        }

        try {
            $publisher->publish(overwriteMedia: (bool) $this->option('overwrite'));
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info('Images et public-content.json publiés dans R2.');

        return self::SUCCESS;
    }
}
