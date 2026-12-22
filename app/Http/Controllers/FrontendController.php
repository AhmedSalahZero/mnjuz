<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller as BaseController;
use App\Http\Resources\FaqResource;
use App\Http\Resources\PageResource;
use App\Models\Addon;
use App\Models\Faq;
use App\Models\Page;
use App\Models\Review;
use App\Models\Setting;
use App\Models\SubscriptionPlan;
use App\Services\UpdateService;
use App\Services\Subscription\PlanChannels;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;

class FrontendController extends BaseController
{
    public function index(Request $request){
        $frontend = Setting::where('key', 'display_frontend')->first();
        $frontend_active = $frontend ? $frontend->value : 1;
        
        if($frontend_active){
            $data['plans'] = SubscriptionPlan::where('status', 'active')->whereNull('deleted_at')->get()
                ->each(fn (SubscriptionPlan $plan) => $plan->setAttribute('channels', PlanChannels::pricing($plan)));
            $data['faqs'] = FaqResource::collection(
                Faq::where('status', '1')->get()
            );
            $data['reviews'] = Review::where('status', 1)->get();
            $data['currency'] = Setting::where('key', 'currency')->first()->value;

            $keys = ['logo', 'company_name', 'address', 'email', 'phone', 'socials', 'trial_period'];
            $data['companyConfig'] = Setting::whereIn('key', $keys)->pluck('value', 'key')->toArray();
            $data['pages'] = Page::get();
            $data['addons'] = Addon::where('status', 1)->where('is_plan_restricted', 1)->pluck('is_active', 'name');
            $data['enable_ai_billing'] = Setting::where('key', 'enable_ai_billing')->value('value') ?? 0;

            return Inertia::render('Frontend/Index', $data);
        } else {
            $keys = ['logo', 'company_name', 'address', 'email', 'phone', 'socials', 'trial_period', 'allow_facebook_login', 'allow_google_login'];
            $data['companyConfig'] = Setting::whereIn('key', $keys)->pluck('value', 'key')->toArray();

            return Inertia::render('Auth/Login', $data);
        }
    }

    public function pages(Request $request, $slug){
        $name = str_replace('-', ' ', $slug);
        $page = Page::where('name', $name)->firstOrFail();

        $data['page'] = new PageResource($page);
        $data['pages'] = Page::get();
        $keys = ['logo', 'company_name', 'address', 'email', 'phone', 'socials', 'trial_period'];
        $data['companyConfig'] = Setting::whereIn('key', $keys)->pluck('value', 'key')->toArray();

        return Inertia::render('Frontend/Dynamic', $data);
    }

    /**
     * الرابطان القصيران مسجّلان في routes/web.php منذ البداية بلا دالّة خلفهما،
     * فكانا يردّان 500. والمحتوى صفحتان في جدول pages يعرضهما pages().
     */
    public function privacy(Request $request){
        return $this->pages($request, 'privacy-policy');
    }

    public function termsOfService(Request $request){
        return $this->pages($request, 'terms-of-service');
    }

    public function changeLanguage($locale){
        app()->setLocale($locale);
        
        // Only set session locale if user is not logged in
        // If user is logged in, they should update their language preference in their profile
        if (!auth()->check()) {
            session()->put('locale', $locale);
        }

        return redirect()->back();
    }
}