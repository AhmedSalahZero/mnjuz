<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\Addon;
use App\Models\LumoraAutomation;
use App\Models\LumoraAutomationRun;
use App\Models\LumoraConnection;
use App\Services\Messaging\Channel;
use App\Models\Team;
use App\Models\Template;
use App\Services\Lumora\LumoraAutomations;
use App\Services\Lumora\LumoraContactGate;
use App\Services\Lumora\LumoraTemplateRules;
use App\Services\TemplateDynamicFields;
use App\Support\OrganizationRole;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Modules\FlowBuilder\Models\Flow;

/** قواعد لامورا: للمالك والمدير، كصفحة الربط. */
class LumoraAutomationController extends Controller
{
    private const RUNS_SHOWN = 50;

    public function index()
    {
        $connection = $this->connection();
        $organizationId = (int) $connection->organization_id;

        return Inertia::render('User/Settings/LumoraAutomations', [
            'title' => __('Lumora rules'),
            'modules' => Addon::get(),
            'rules' => LumoraAutomation::where('organization_id', $organizationId)->orderBy('id')->get()->map(fn (LumoraAutomation $rule) => [
                'uuid' => $rule->uuid,
                'name' => $rule->name,
                'event' => $rule->event,
                'branch_ids' => $rule->branch_ids ?? [],
                'template_id' => $rule->template_id,
                'variables' => $rule->variables ?? [],
                'buttons' => (object) ($rule->buttons ?? []),
                'delay_minutes' => $rule->delay_minutes,
                'is_active' => $rule->is_active,
            ]),
            'templates' => $this->templates($organizationId),
            // زر القالب يبدأ مساراً منشوراً على واتساب وحده (startFlowFromButton).
            'flows' => Flow::where('organization_id', $organizationId)->where('status', 'active')->forChannel(Channel::WHATSAPP)->orderBy('name')->get(['id', 'name']),
            'branches' => array_map(fn ($b) => ['id' => $b['id'], 'name' => $b['name']], $connection->branches),
            'events' => LumoraAutomation::EVENTS,
            'contactFields' => TemplateDynamicFields::options($organizationId),
            'bookingFields' => LumoraAutomations::BOOKING_FIELDS,
            'maxDelay' => LumoraAutomation::MAX_DELAY,
            'runs' => $this->runs($organizationId),
        ]);
    }

    public function store(Request $request)
    {
        $connection = $this->connection();
        LumoraAutomation::create($this->validated($request, $connection) + [
            'organization_id' => $connection->organization_id,
            'connection_id' => $connection->id,
            'created_by' => auth()->id(),
        ]);

        return back()->with('status', ['type' => 'success', 'message' => __('The rule was saved.')]);
    }

    public function update(Request $request, string $uuid)
    {
        $connection = $this->connection();
        $this->rule($connection, $uuid)->update($this->validated($request, $connection));

        return back()->with('status', ['type' => 'success', 'message' => __('The rule was saved.')]);
    }

    public function destroy(string $uuid)
    {
        $rule = $this->rule($this->connection(), $uuid);
        LumoraAutomationRun::where('automation_id', $rule->id)->where('status', LumoraAutomationRun::PENDING)
            ->update(['status' => LumoraAutomationRun::CANCELLED, 'reason' => 'rule_off']);
        $rule->delete();

        return back()->with('status', ['type' => 'success', 'message' => __('The rule was deleted.')]);
    }

    private function validated(Request $request, LumoraConnection $connection): array
    {
        $organizationId = (int) $connection->organization_id;
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'event' => ['required', Rule::in(LumoraAutomation::EVENTS)],
            'template_id' => ['required', 'integer'],
            'variables' => ['present', 'array', 'max:20'],
            'variables.*.source' => ['required', Rule::in(['text', 'contact', 'booking'])],
            'variables.*.value' => ['required', 'string', 'max:200'],
            'buttons' => ['present', 'array', 'max:10'],
            'buttons.*' => ['nullable', 'integer'],
            'delay_minutes' => ['required', 'integer', 'min:0', 'max:' . LumoraAutomation::MAX_DELAY],
            'branch_ids' => ['present', 'array'],
            'branch_ids.*' => ['string', Rule::in(array_column($connection->branches, 'id'))],
            'is_active' => ['required', 'boolean'],
        ]);

        $template = Template::where('organization_id', $organizationId)->whereKey($data['template_id'])->first();
        $shape = $template ? LumoraTemplateRules::shape($template) : null;
        if ($shape === null) {
            throw ValidationException::withMessages(['template_id' => __('This template cannot be used in a rule. Choose an approved template without a media header or variable buttons.')]);
        }
        if (count($data['variables']) !== $shape['variables']) {
            throw ValidationException::withMessages(['variables' => __('Fill every variable of the template.')]);
        }

        $contactFields = TemplateDynamicFields::knownIds($organizationId);
        foreach ($data['variables'] as $i => $variable) {
            $known = match ($variable['source']) {
                'contact' => in_array($variable['value'], $contactFields, true),
                'booking' => in_array($variable['value'], LumoraAutomations::BOOKING_FIELDS, true),
                default => true,
            };
            if (!$known) {
                throw ValidationException::withMessages(["variables.{$i}.value" => __('Choose a value from the list.')]);
            }
        }

        $indexes = array_column($shape['buttons'], 'index');
        $buttons = [];
        foreach ($data['buttons'] as $index => $flowId) {
            if ($flowId === null || $flowId === '') {
                continue;
            }
            $valid = in_array((int) $index, $indexes, true)
                && Flow::where('organization_id', $organizationId)->where('status', 'active')->forChannel(Channel::WHATSAPP)->whereKey((int) $flowId)->exists();
            if (!$valid) {
                throw ValidationException::withMessages(["buttons.{$index}" => __('Choose a flow from the list.')]);
            }
            $buttons[(string) (int) $index] = (int) $flowId;
        }

        return [
            'name' => $data['name'],
            'event' => $data['event'],
            'template_id' => $template->id,
            'variables' => array_values(array_map(fn ($v) => ['source' => $v['source'], 'value' => $v['value']], $data['variables'])),
            'buttons' => $buttons,
            'delay_minutes' => (int) $data['delay_minutes'],
            'branch_ids' => array_values(array_unique($data['branch_ids'])) ?: null,
            'is_active' => (bool) $data['is_active'],
        ];
    }

    private function templates(int $organizationId): array
    {
        return Template::where('organization_id', $organizationId)->where('status', 'APPROVED')->orderBy('name')->get()
            ->map(function (Template $template) {
                $shape = LumoraTemplateRules::shape($template);
                $body = $template->component('BODY')['text'] ?? '';

                return $shape === null ? null : [
                    'id' => $template->id,
                    'name' => $template->name,
                    'language' => $template->language,
                    'category' => $template->category,
                    'body' => $body,
                ] + $shape;
            })->filter()->values()->all();
    }

    private function runs(int $organizationId): array
    {
        return LumoraAutomationRun::with('automation:id,name')
            ->where('organization_id', $organizationId)
            ->orderByDesc('id')->limit(self::RUNS_SHOWN)->get()
            ->map(fn (LumoraAutomationRun $run) => [
                'id' => $run->id,
                'rule' => $run->automation?->name,
                'reference' => $run->reference,
                'status' => $run->status,
                'reason' => $run->reason,
                'due_at' => $run->due_at?->toIso8601String(),
                'sent_at' => $run->sent_at?->toIso8601String(),
            ])->all();
    }

    private function rule(LumoraConnection $connection, string $uuid): LumoraAutomation
    {
        return LumoraAutomation::where('organization_id', $connection->organization_id)->where('uuid', $uuid)->firstOrFail();
    }

    private function connection(): LumoraConnection
    {
        $organizationId = (int) session('current_organization');
        abort_unless($organizationId && LumoraContactGate::moduleEnabled($organizationId), 404);

        $role = Team::where('organization_id', $organizationId)->where('user_id', auth()->id())->value('role');
        abort_unless(OrganizationRole::isPrivileged($role), 403);

        $connection = LumoraConnection::where('organization_id', $organizationId)->first();
        abort_unless($connection !== null, 404);

        return $connection;
    }
}
