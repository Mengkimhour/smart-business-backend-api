<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class NotificationMarkReadTest extends TestCase
{
    private User $sokha;

    private function notification(array $attributes): Notification
    {
        return Notification::create(array_merge([
            'business_id' => $this->sokha->business_id,
            'type' => 'info',
            'title' => 'Notification',
            'message' => 'Message',
            'link' => '/notifications',
        ], $attributes));
    }

    private function markRead(array $ids): TestResponse
    {
        return $this->postJson('/api/v1/notifications/read', ['ids' => $ids]);
    }

    private function readAt(int $id): ?string
    {
        // Personal notifications use notifications.read_at. Shared ones are read
        // per user in notification_reads (ISSUE-037).
        return Notification::withoutGlobalScopes()->whereKey($id)->value('read_at')
            ?? DB::table('notification_reads')
                ->where('notification_id', $id)
                ->where('user_id', $this->sokha->id)
                ->value('read_at');
    }

    public function test_missing_ids_returns_422(): void
    {
        $this->actingAsRole('sokha@sbs.com');

        $this->postJson('/api/v1/notifications/read', [])
            ->assertStatus(422);
    }

    public function test_ids_as_string_returns_422(): void
    {
        $this->actingAsRole('sokha@sbs.com');

        $this->postJson('/api/v1/notifications/read', ['ids' => '1'])
            ->assertStatus(422);
    }

    public function test_non_integer_ids_return_422(): void
    {
        $this->actingAsRole('sokha@sbs.com');

        $this->postJson('/api/v1/notifications/read', ['ids' => [1, 'not-an-int']])
            ->assertStatus(422);
    }

    public function test_valid_ids_mark_only_requested_eligible_unread_notifications(): void
    {
        $this->actingAsRole('sokha@sbs.com');

        $dara = User::where('email', 'dara@sbs.com')->firstOrFail();

        $sokhaNotification = $this->notification(['user_id' => $this->sokha->id]);
        $daraNotification = $this->notification(['user_id' => $dara->id]);
        $systemNotification = $this->notification(['user_id' => null]);
        $unrequestedNotification = $this->notification([
            'user_id' => $this->sokha->id,
        ]);

        $this->markRead([$sokhaNotification->id, $daraNotification->id, $systemNotification->id])
            ->assertOk();

        $this->assertNotNull($this->readAt($sokhaNotification->id));
        $this->assertNotNull($this->readAt($systemNotification->id));
        $this->assertNull($this->readAt($daraNotification->id));
        $this->assertNull($this->readAt($unrequestedNotification->id));
    }

    public function test_user_cannot_update_other_users_personal_notification(): void
    {
        $this->actingAsRole('sokha@sbs.com');

        $dara = User::where('email', 'dara@sbs.com')->firstOrFail();

        $daraNotification = $this->notification(['user_id' => $dara->id]);

        $this->markRead([$daraNotification->id])
            ->assertOk();

        $this->assertNull($this->readAt($daraNotification->id));
    }

    public function test_shared_system_notification_can_be_marked_read(): void
    {
        $this->actingAsRole('sokha@sbs.com');

        $systemNotification = $this->notification(['user_id' => null]);

        $this->markRead([$systemNotification->id])
            ->assertOk();

        $this->assertNotNull($this->readAt($systemNotification->id));
    }

    public function test_cross_business_notification_is_isolated(): void
    {
        $this->actingAsRole('sokha@sbs.com');

        $otherBusiness = Business::create([
            'name' => 'Other Notification Business',
            'currency' => 'USD',
        ]);

        $crossBusiness = Notification::withoutGlobalScopes()->create([
            'business_id' => $otherBusiness->id,
            'user_id' => $this->sokha->id,
            'type' => 'info',
            'title' => 'Other Business Notification',
            'message' => 'Should not be readable',
        ]);

        $this->markRead([$crossBusiness->id])
            ->assertOk();

        $this->assertNull($this->readAt($crossBusiness->id));
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->sokha = User::where('email', 'sokha@sbs.com')->firstOrFail();
    }
}
