<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\PreviewPlatformAnnouncementAudience;
use App\Http\Requests\StorePlatformAnnouncement;
use App\Http\Resources\PlatformAnnouncementRecipientResource;
use App\Http\Resources\PlatformAnnouncementResource;
use App\Models\PlatformAnnouncement;
use App\Models\SubscriptionPlan;
use App\Services\PlatformAnnouncements\PlatformAnnouncementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * الرسائل الجماعية من أدمن المنصّة إلى ملّاك المنشآت: السجلّ، والإنشاء
 * (بعدّ قبل الإرسال)، وتفاصيل كل رسالة لكل منشأة.
 */
class PlatformAnnouncementController extends Controller
{
    public function __construct(private PlatformAnnouncementService $service)
    {
    }

    public function index(): Response
    {
        return Inertia::render('Admin/PlatformAnnouncement/Index', [
            'title' => __('Bulk messages'),
            'allowCreate' => true,
            'rows' => PlatformAnnouncementResource::collection($this->service->history()),
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('Admin/PlatformAnnouncement/Create', [
            'title' => __('New bulk message'),
            'plans' => SubscriptionPlan::where('status', '!=', 'deleted')->orderBy('name')->get(['uuid', 'name'])
                ->map(fn ($plan) => ['uuid' => $plan->uuid, 'name' => $plan->name])->values(),
            'channels' => $this->service->channelReadiness(),
            'limits' => PlatformAnnouncement::LIMITS,
        ]);
    }

    public function preview(PreviewPlatformAnnouncementAudience $request): JsonResponse
    {
        return response()->json($this->service->preview($request->validated('channel'), $request->audience()));
    }

    public function organizations(Request $request): JsonResponse
    {
        return response()->json($this->service->searchOrganizations($request->query('search'), (int) $request->query('page', 1)));
    }

    public function store(StorePlatformAnnouncement $request): RedirectResponse
    {
        $announcement = $this->service->create($request->validated(), $request->audience(), $request->user('admin'));

        return redirect('/admin/announcements/' . $announcement->uuid)->with('status', [
            'type' => 'success',
            'message' => __('The message is being sent.'),
        ]);
    }

    public function show(Request $request, string $uuid): Response
    {
        $announcement = PlatformAnnouncement::where('uuid', $uuid)->with('creator:id,first_name,last_name')->firstOrFail();
        $filters = [
            'search' => (string) $request->query('search', ''),
            'status' => (string) $request->query('status', ''),
        ];

        return Inertia::render('Admin/PlatformAnnouncement/Show', [
            'title' => $announcement->title,
            'announcement' => (new PlatformAnnouncementResource($announcement))->resolve(),
            'counts' => $this->service->counts($announcement),
            'statusFilters' => PlatformAnnouncementService::statusFilters($announcement->channel),
            'filters' => $filters,
            'rows' => PlatformAnnouncementRecipientResource::collection(
                $this->service->recipients($announcement, $filters['search'], $filters['status'])
            ),
        ]);
    }
}
