<?php

namespace App\Observers;

use App\Models\Category;
use App\Services\PublicContentPublisher;

class CategoryObserver
{
    public function saved(Category $category): void
    {
        app(PublicContentPublisher::class)->publish(false);
    }

    public function deleted(Category $category): void
    {
        app(PublicContentPublisher::class)->publish(false);
    }
}
