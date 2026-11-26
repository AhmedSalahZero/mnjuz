<?php

namespace App\Http\Resources;

use App\Helpers\MessagingWindowHelper;
use App\Models\Contact;
use App\Models\Organization;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Propaganistas\LaravelPhone\PhoneNumber;

class ContactResource extends JsonResource
{
    /** @var array<string, array> قدرات كل قناة مرّة واحدة لكل طلب، لا لكل جهة في القائمة. */
    private static array $capabilities = [];

    private static function capabilitiesFor(string $channel): array
    {
        return self::$capabilities[$channel] ??= app(\App\Services\Messaging\ChannelManager::class)->capabilities($channel)->toArray();
    }

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
		$organization =$this->organization ;
		$shouldBeEncrypted = Contact::contactPhoneNumberShouldEncrypted($organization);
		$this->encryptPhoneNumber($shouldBeEncrypted);
        $messagingWindow = MessagingWindowHelper::payloadForContact($this->resource);
		 return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'first_name' => $this->first_name,
            'last_name' => $this->last_name,
            'phone' => $this->phone,
            'email' => $this->email,
            'organization_id' => $this->organization_id,
            'latest_chat_created_at' => $this->latest_chat_created_at,
            'is_blocked' => $this->is_blocked,
            'is_favorite' => $this->is_favorite,
            // إضافيّان: ألغى الاشتراك في العروض؟ ومتى (ISO 8601). انظر MOBILE_CONTACT_MARKETING.md.
            ...\App\Services\MarketingOptOut::payload($this->resource),
			// 'is_new_contact'=>$this->is_new_contact,
            'ticket_status' => $this->ticket_status ?? null,
            'ticket_assigned_to' => $this->ticket_assigned_to ?? null,
            'full_name' => $this->full_name,
            'formatted_phone_number' => $this->formatted_phone_number,
            // القناة وما تدعمه: التطبيق يُخفي ما لا تدعمه (القوالب، الموقع)
            // ويرسل لجهات بلا رقم بـ contact_uuid. انظر MOBILE_WEBCHAT.md.
            'channel' => $this->channel ?: \App\Services\Messaging\Channel::DEFAULT,
            'channel_capabilities' => self::capabilitiesFor($this->channel ?: \App\Services\Messaging\Channel::DEFAULT),
            // إضافية: معرّف العميل لدى المنصّة، واسمه الظاهر عليها (@username)
            // ليعرضه التطبيق مكان الرقم لجهات بلا رقم.
            'channel_identifier' => $this->channel_identifier,
            'channel_username' => $this->resource->channelUsername(),
            'webchat_visitor' => $this->whenLoaded('webchatVisitor', fn () => $this->webchatVisitor?->agentView($shouldBeEncrypted)),
            
            'last_chat' => $this->whenLoaded('lastChat', function() {
			
                return [
                 //   'id' => $this->lastChat->id,
                   // 'uuid' => $this->lastChat->uuid,
                 //   'organization_id' => $this->lastChat->organization_id,
                 //   'wam_id' => $this->lastChat->wam_id,
                  //  'contact_id' => $this->lastChat->contact_id,
                   // 'user_id' => $this->lastChat->user_id,
                   // 'type' => $this->lastChat->type,
                    'metadata' => $this->lastChat->metadata,
                   // 'media_id' => $this->lastChat->media_id,
                 //   'status' => $this->lastChat->status,
                  //  'is_read' => $this->lastChat->is_read,
                 //   'deleted_by' => $this->lastChat->deleted_by,
                    'deleted_at' => $this->lastChat->deleted_at,
                    'created_at' => $this->lastChat->created_at,
              //     'media' => $this->lastChat->media,
                ];
            }),

            'last_inbound_chat_created_at' => $messagingWindow['last_inbound_chat_created_at'],
            'last_inbound_chat_created_at_iso' => $messagingWindow['last_inbound_chat_created_at_iso'],
            'last_inbound_chat' => $messagingWindow['last_inbound_chat'],
            'is_messaging_window_open' => $messagingWindow['is_messaging_window_open'],
            // null = بلا نافذة (تيليجرام والمحادثة المباشرة): لا شريط «٢٤ ساعة».
            'messaging_window_hours' => $messagingWindow['messaging_window_hours'],
       
            'unread_messages' => $this->unread_messages_count ?? 0,

            'groups' => $this->whenLoaded('contactGroups', function () {
                return $this->contactGroups->map(fn ($g) => ['id' => $g->id, 'name' => $g->name])->values()->all();
            }),
            'categories' => $this->whenLoaded('contactCategories', function () {
                return $this->contactCategories->map(fn ($c) => [
                    'id' => $c->id,
                    'name' => $c->name,
                    'background_color' => $c->background_color ?? '#22c55e',
                    'text_color' => $c->text_color ?? '#ffffff',
                ])->values()->all();
            }),
        ];
		
      
    }
}
