<?php

namespace App\Observers;

use App\Support\HeaderSearchIndex;
use Illuminate\Database\Eloquent\Model;

class HeaderSearchIndexObserver
{
    public function saved(Model $model): void
    {
        HeaderSearchIndex::forget();
    }

    public function deleted(Model $model): void
    {
        HeaderSearchIndex::forget();
    }
}
