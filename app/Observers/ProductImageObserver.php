<?php

namespace App\Observers;

use App\Models\ProductImage;
use App\Services\PublicContentPublisher;

class ProductImageObserver
{
    public function saved(ProductImage $image): void
    {
        app(PublicContentPublisher::class)->publishImage($image);
    }

    public function deleted(ProductImage $image): void
    {
        app(PublicContentPublisher::class)->publish(false);
    }
}
