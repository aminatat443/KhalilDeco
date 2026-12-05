<?php

namespace App\Observers;

use App\Models\Product;
use App\Services\PublicContentPublisher;

class ProductObserver
{
    public function saved(Product $product): void
    {
        app(PublicContentPublisher::class)->publish(false);
    }

    public function deleted(Product $product): void
    {
        app(PublicContentPublisher::class)->publish(false);
    }
}
