<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Controllers\User\Concerns\OpensSalla;
use App\Models\Addon;
use App\Models\Organization;
use App\Models\SallaAutomation;
use App\Models\SallaAutomationRun;
use App\Models\Template;
use App\Services\Lumora\LumoraTemplateRules;
use App\Services\PhoneService;
use App\Services\Salla\SallaConnector;
use App\Services\Salla\SallaMessage;
use App\Services\Salla\SallaReport;
use App\Services\TemplateDynamicFields;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/** قواعد رسائل سلة: للمالك والمدير، كصفحة الربط. */
class SallaAutomationController extends Controller
{
    use OpensSalla;

    private const RUNS_SHOWN = 50;

    public function index()
    {
        $organizationId = $this->organizationId();
        $events = SallaAutomation::events();
        $templates = $this->templates($organizationId);
        $buttons = array_column($templates, 'buttons', 'id');

        return Inertia::render('User/Settings/SallaAutomations', [
            'title' => __('Salla rules'),
            'modules' => Addon::get(),
            'rules' => SallaAutomation::where('organization_id', $organizationId)->orderBy('id')->get()->map(fn (SallaAutomation $rule) => [
                'uuid' => $rule->uuid,
                'name' => $rule->name,
                'event' => $rule->event,
                'template_id' => $rule->template_id,
                'variables' => $rule->variables ?? [],
                'buttons' => (object) $rule->buttonsIn($buttons[$rule->template_id] ?? []),
                'delay_minutes' => $rule->delay_minutes,
                'notify_phone' => $rule->notify_phone,
                'is_active' => $rule->is_active,
            ]),
            'templates' => $templates,
            'events' => $events,
            'fields' => collect(SallaAutomation::EVENTS)->mapWithKeys(fn ($event) => [$event => SallaMessage::fields($event)]),
            'contactFields' => TemplateDynamicFields::options($organizationId),
            'maxDelay' => SallaAutomation::MAX_DELAY,
            'runs' => $this->runs($organizationId),
            'report' => in_array(SallaAutomation::CART, $events, true) ? SallaReport::summary($organizationId) : null,
        ]);
    }

    public function store(Request $request)
    {
        $organizationId = $this->organizationId();
        SallaAutomation::create($this->validated($request, $organizationId) + ['organization_id' => $organizationId, 'created_by' => auth()->id()]);

        return back()->with('status', ['type' => 'success', 'message' => __('The rule was saved.')]);
    }

    public function update(Request $request, string $uuid)
    {
        $organizationId = $this->organizationId();
        $rule = $this->rule($organizationId, $uuid);
        $message = 'The rule was saved.';
        try {
            $values = $this->validated($request, $organizationId);
        } catch (ValidationException $e) {
            $values = $this->turnsOffUnusable($request, $rule) ?? throw $e;
            $message = 'The rule is off. Only its name and delay were saved, because the template no longer fits it.';
        }
        $rule->update($values);

        return back()->with('status', ['type' => 'success', 'message' => __($message)]);
    }

    public function destroy(string $uuid)
    {
        $rule = $this->rule($this->organizationId(), $uuid);
        SallaAutomationRun::where('automation_id', $rule->id)->where('status', SallaAutomationRun::PENDING)
            ->update(['status' => SallaAutomationRun::CANCELLED, 'reason' => 'rule_off', 'updated_at' => now()]);
        $rule->delete();

        return back()->with('status', ['type' => 'success', 'message' => __('The rule was deleted.')]);
    }

    /**
     * إيقاف قاعدة لم يعد قالبها أو حدثها يناسبها: باقي حقولها لا يمكن حفظه.
     *
     * null = القاعدة تعمل كما هي، أو الطلب ليس إيقافاً: خطأ الحقول يظهر للتاجر.
     */
    private function turnsOffUnusable(Request $request, SallaAutomation $rule): ?array
    {
        $same = (int) $request->input('template_id') === (int) $rule->template_id && $request->input('event') === $rule->event;
        if (!$same || $request->boolean('is_active') || $this->stillFits($rule)) {
            return null;
        }

        return $request->validate(array_intersect_key($this->rules(), ['name' => 1, 'delay_minutes' => 1]), $this->messages()) + ['is_active' => false];
    }

    private function stillFits(SallaAutomation $rule): bool
    {
        $template = Template::where('organization_id', $rule->organization_id)->whereKey($rule->template_id)->first();
        $shape = $template ? LumoraTemplateRules::shape($template) : null;

        return $shape !== null && in_array($rule->event, SallaAutomation::events(), true)
            && count((array) $rule->variables) === $shape['variables']
            && count($rule->buttonsIn($shape['buttons'])) === count((array) $rule->buttons);
    }

    private function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'event' => ['required', Rule::in(SallaAutomation::events())],
            'template_id' => ['required', 'integer'],
            'variables' => ['present', 'array', 'max:20'],
            'variables.*.source' => ['required', Rule::in(['text', 'contact', 'salla'])],
            'variables.*.value' => ['required', 'string', 'max:200'],
            'buttons' => ['present', 'array', 'max:10'],
            'buttons.*' => ['nullable', Rule::in(['confirm', 'cancel'])],
            // اسم كل زر كما رآه التاجر.
            'button_texts' => ['nullable', 'array', 'max:10'],
            'button_texts.*' => ['nullable', 'string', 'max:100'],
            'delay_minutes' => ['required', 'integer', 'min:0', 'max:' . SallaAutomation::MAX_DELAY],
            'notify_phone' => ['nullable', 'required_if:event,' . SallaAutomation::NEW_ORDER, 'string', 'max:32'],
            'is_active' => ['required', 'boolean'],
        ];
    }

    private function messages(): array
    {
        return [
            'notify_phone.required_if' => __('Write the mobile number that gets the message.'),
            'delay_minutes.max' => __('The longest delay is 7 days.'),
        ];
    }

    private function validated(Request $request, int $organizationId): array
    {
        $data = $request->validate($this->rules(), $this->messages());

        $template = Template::where('organization_id', $organizationId)->whereKey($data['template_id'])->first();
        $shape = $template ? LumoraTemplateRules::shape($template) : null;
        if ($shape === null) {
            throw ValidationException::withMessages(['template_id' => __('This template cannot be used in a rule. Choose an approved template without a media header or variable buttons.')]);
        }
        if (count($data['variables']) !== $shape['variables']) {
            throw ValidationException::withMessages(['variables' => __('Fill every variable of the template.')]);
        }

        $known = ['contact' => TemplateDynamicFields::knownIds($organizationId), 'salla' => SallaMessage::fields($data['event'])];
        foreach (array_values($data['variables']) as $i => $variable) {
            if (isset($known[$variable['source']]) && !in_array($variable['value'], $known[$variable['source']], true)) {
                throw ValidationException::withMessages(["variables.{$i}.value" => __('Choose a value from the list.')]);
            }
        }

        return [
            'name' => $data['name'],
            'event' => $data['event'],
            'template_id' => $template->id,
            'variables' => array_values(array_map(fn ($v) => ['source' => $v['source'], 'value' => $v['value']], $data['variables'])),
            'buttons' => $data['event'] === SallaAutomation::COD ? $this->buttons($data['buttons'], $data['button_texts'] ?? [], array_column($shape['buttons'], 'text', 'index')) : null,
            'delay_minutes' => (int) $data['delay_minutes'],
            'notify_phone' => $data['event'] === SallaAutomation::NEW_ORDER ? $this->notifyPhone($organizationId, (string) $data['notify_phone']) : null,
            'is_active' => (bool) $data['is_active'],
        ];
    }

    /** زر واحد يؤكد، وواحد على الأكثر يلغي. */
    private function buttons(array $buttons, array $seen, array $texts): array
    {
        $buttons = array_filter($buttons, 'filled');
        $counts = array_count_values($buttons) + ['confirm' => 0, 'cancel' => 0];
        if (array_diff_key($buttons, $texts) !== [] || $counts['confirm'] !== 1 || $counts['cancel'] > 1) {
            throw ValidationException::withMessages(['buttons' => __('Choose one button to confirm the order, and at most one to ask for cancelling it.')]);
        }

        // القالب تغيّر والصفحة مفتوحة: «تأكيد» فيها قد يكون «إلغاء» الآن.
        foreach (array_keys($buttons) as $index) {
            if (trim((string) ($seen[$index] ?? '')) !== trim((string) $texts[$index])) {
                throw ValidationException::withMessages(['buttons' => __('The template buttons have changed. Choose what each button does again.')]);
            }
        }

        return array_combine(array_map(fn ($index) => $texts[$index], array_keys($buttons)), $buttons);
    }

    private function notifyPhone(int $organizationId, string $typed): string
    {
        $phone = PhoneService::toE164($typed);
        if ($phone === null) {
            throw ValidationException::withMessages(['notify_phone' => __('Write the number with the country code, for example 9665XXXXXXXX.')]);
        }

        $metadata = json_decode((string) Organization::whereKey($organizationId)->value('metadata'), true);
        if (PhoneService::toE164($metadata['whatsapp']['display_phone_number'] ?? null) === $phone) {
            throw ValidationException::withMessages(['notify_phone' => __('This is the WhatsApp number the messages are sent from. Write another number.')]);
        }

        return $phone;
    }

    private function templates(int $organizationId): array
    {
        return Template::where('organization_id', $organizationId)->where('status', 'APPROVED')->orderBy('name')->get()
            ->map(function (Template $template) {
                $shape = LumoraTemplateRules::shape($template);

                return $shape === null ? null : [
                    'id' => $template->id,
                    'name' => $template->name,
                    'language' => $template->language,
                    'body' => $template->component('BODY')['text'] ?? '',
                ] + $shape;
            })->filter()->values()->all();
    }

    private function runs(int $organizationId): array
    {
        return SallaAutomationRun::with('automation:id,name')
            ->where('organization_id', $organizationId)
            ->orderByDesc('id')->limit(self::RUNS_SHOWN)->get()
            ->map(fn (SallaAutomationRun $run) => [
                'id' => $run->id,
                'rule' => $run->automation?->name,
                'reference' => $run->reference,
                'customer' => $run->customer_name,
                'status' => $run->status,
                'reason' => $run->reason,
                'due_at' => $run->due_at?->toIso8601String(),
                'sent_at' => $run->sent_at?->toIso8601String(),
            ])->all();
    }

    private function rule(int $organizationId, string $uuid): SallaAutomation
    {
        return SallaAutomation::where('organization_id', $organizationId)->where('uuid', $uuid)->firstOrFail();
    }

    private function organizationId(): int
    {
        $organizationId = $this->sallaOrganizationId();
        abort_unless(SallaConnector::connectionOf($organizationId) !== null, 404);

        return $organizationId;
    }
}
