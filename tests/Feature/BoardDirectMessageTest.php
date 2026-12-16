<?php

namespace Tests\Feature;

use App\Models\BoardMember;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class BoardDirectMessageTest extends TestCase
{
    use RefreshDatabase;

    private function boardUrl(string $path): string
    {
        return 'https://theboard.clubhouseoncastell.com'.$path;
    }

    private function member(string $name, string $email): BoardMember
    {
        $member = BoardMember::create([
            'name' => $name,
            'email' => $email,
            'password' => 'SecurePassword123!',
        ]);
        $member->forceFill(['status' => 'active'])->save();

        return $member;
    }

    public function test_direct_message_is_delivered_only_to_the_selected_member(): void
    {
        $sender = $this->member('Ada Sender', 'dm-sender@example.test');
        $recipient = $this->member('Bea Recipient', 'dm-recipient@example.test');
        $outsider = $this->member('Cal Outsider', 'dm-outsider@example.test');

        $created = $this->actingAs($sender, 'board')->postJson($this->boardUrl('/api/conversations'), [
            'type' => 'direct',
            'member_ids' => [$recipient->id],
        ])->assertCreated();

        $conversationId = $created->json('id');
        $this->assertEqualsCanonicalizing(
            [$sender->id, $recipient->id],
            DB::table('board_conversation_members')->where('conversation_id', $conversationId)->pluck('member_id')->all()
        );

        $this->actingAs($sender, 'board')->postJson($this->boardUrl('/api/conversations/'.$conversationId.'/messages'), [
            'body' => 'Hello Bea',
        ])->assertCreated();

        $this->actingAs($recipient, 'board')
            ->getJson($this->boardUrl('/api/conversations/'.$conversationId.'/messages'))
            ->assertOk()
            ->assertJsonPath('data.0.body', 'Hello Bea')
            ->assertJsonPath('data.0.sender_id', $sender->id);

        $this->assertDatabaseHas('board_notifications', [
            'member_id' => $recipient->id,
            'category' => 'messages',
            'title' => 'New message from Ada Sender',
        ]);
        $this->assertDatabaseMissing('board_notifications', [
            'member_id' => $sender->id,
            'category' => 'messages',
        ]);
        $this->assertDatabaseMissing('board_notifications', [
            'member_id' => $outsider->id,
            'category' => 'messages',
        ]);

        $this->actingAs($outsider, 'board')
            ->getJson($this->boardUrl('/api/conversations/'.$conversationId.'/messages'))
            ->assertNotFound();
    }

    public function test_message_composer_clears_only_after_a_successful_send(): void
    {
        $member = $this->member('Page Member', 'dm-page@example.test');

        $html = $this->actingAs($member, 'board')->get($this->boardUrl('/home'))->assertOk()->getContent();

        $this->assertStringContainsString('id="conversation-recipient-count"', $html);
        $this->assertStringContainsString('0 members selected', $html);
        $this->assertStringNotContainsString('id="conversation-members" multiple', $html);
        $this->assertStringContainsString('function clearMessageForm', $html);
        $this->assertStringContainsString('function clearConversationDraft', $html);

        $chat = strstr($html, "document.getElementById('chat').onsubmit");
        $this->assertNotFalse($chat);
        $success = strpos($chat, 'await api(');
        $clear = strpos($chat, 'clearMessageForm(form)');
        $failure = strpos($chat, 'catch(error)');
        $this->assertNotFalse($success);
        $this->assertNotFalse($clear);
        $this->assertNotFalse($failure);
        $this->assertTrue($success < $clear && $clear < $failure);

        $draft = strstr($html, "document.getElementById('new-conversation').onsubmit");
        $this->assertNotFalse($draft);
        $draftSuccess = strpos($draft, 'await api(');
        $draftClear = strpos($draft, 'clearConversationDraft(form)');
        $draftFailure = strpos($draft, 'catch(error)');
        $this->assertTrue($draftSuccess < $draftClear && $draftClear < $draftFailure);
    }
}
