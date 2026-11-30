<?php

declare(strict_types=1);

namespace App\Providers;

use App\Models\Bundle;
use App\Models\Category;
use App\Models\Course;
use App\Models\DigitalAsset;
use App\Models\Enrollment;
use App\Models\PaymentTransaction;
use App\Models\Refund;
use App\Models\Seminar;
use App\Models\Term;
use App\Observers\CategorySearchIndexObserver;
use App\Observers\EnrollmentObserver;
use App\Observers\PaymentTransactionObserver;
use App\Observers\ProductableAvailabilityObserver;
use App\Observers\RefundObserver;
use App\Observers\TermAvailabilityObserver;
use App\Subscribers\CampaignEventSubscriber;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

final class EventServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Wallet campaign event dispatch is mapped explicitly via a subscriber
        // (deliberate deviation from auto-discovered one-listener-per-event).
        Event::subscribe(CampaignEventSubscriber::class);

        Category::observe(CategorySearchIndexObserver::class);
        Course::observe(ProductableAvailabilityObserver::class);
        Seminar::observe(ProductableAvailabilityObserver::class);
        DigitalAsset::observe(ProductableAvailabilityObserver::class);
        // Bundle is the fourth productable: without it a bundle status change never
        // refreshes the denormalized availability snapshot of its products, so a
        // published bundle could stay out of the catalogue listings and an archived
        // one could stay in them until the hourly availability reindex.
        Bundle::observe(ProductableAvailabilityObserver::class);
        Term::observe(TermAvailabilityObserver::class);
        Enrollment::observe(EnrollmentObserver::class);
        PaymentTransaction::observe(PaymentTransactionObserver::class);
        Refund::observe(RefundObserver::class);
    }
}
