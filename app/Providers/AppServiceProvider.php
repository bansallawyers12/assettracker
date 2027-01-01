<?php

namespace App\Providers;

use App\Models\Asset;
use App\Models\BusinessEntity;
use App\Models\EntityPerson;
use App\Models\Person;
use App\Models\Transaction;
use App\Observers\HeaderSearchIndexObserver;
use App\Observers\TransactionObserver;
use App\Support\PasswordPolicy;
use App\Support\WorkingEntityScope;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    public function register()
    {
        //
    }

    public function boot()
    {
        Validator::replacer('uploaded', function (string $message, string $attribute, string $rule, array $parameters, \Illuminate\Validation\Validator $validator): string {
            $value = data_get($validator->getData(), $attribute);
            if (! $value instanceof UploadedFile) {
                return $message;
            }
            $detail = trim($value->getErrorMessage());
            if ($detail !== '') {
                return $detail;
            }
            if (! $value->isValid()) {
                return 'The file did not upload correctly (the server could not verify the temporary upload). Check PHP upload_tmp_dir, free disk space, upload_max_filesize, and post_max_size for your web SAPI (not only CLI), then retry.';
            }

            return $message;
        });

        Transaction::observe(TransactionObserver::class);

        BusinessEntity::observe(HeaderSearchIndexObserver::class);
        Asset::observe(HeaderSearchIndexObserver::class);
        Person::observe(HeaderSearchIndexObserver::class);
        EntityPerson::observe(HeaderSearchIndexObserver::class);

        Password::defaults(fn () => PasswordPolicy::rule());

        View::composer('layouts.navigation', function ($view) {
            $emptySwitcher = [
                'workingEntityOptions' => collect(),
                'workingEntityId' => null,
                'workingEntityName' => null,
            ];

            if (! auth()->check() || ! Gate::allows('viewAny', BusinessEntity::class)) {
                $view->with($emptySwitcher);

                return;
            }

            $scope = app(WorkingEntityScope::class);
            $selected = $scope->selectedEntity();

            $view->with('workingEntityOptions', $scope->options());
            $view->with('workingEntityId', $selected?->id);
            $view->with('workingEntityName', $selected?->legal_name);
        });

        $glReportViews = [
            'financial-reports.profit-loss',
            'financial-reports.gst',
            'financial-reports.balance-sheet',
            'financial-reports.trial-balance',
            'financial-reports.cash-flow',
            'financial-reports.account-transactions',
            'financial-reports.tracking-categories',
            'financial-reports.journal-entries-index',
            'financial-reports.journal-entry-show',
            'financial-reports.journal-report',
        ];

        View::composer($glReportViews, function ($view) {
            if (! array_key_exists('businessEntities', $view->getData())) {
                $view->with(
                    'businessEntities',
                    BusinessEntity::forFinancialReports()->orderBy('legal_name')->get()
                );
            }
        });
    }
}
