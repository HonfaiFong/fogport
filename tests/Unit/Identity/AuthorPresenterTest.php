<?php

declare(strict_types=1);

namespace tests\Unit\Identity;

use app\Modules\Identity\Model\Persona;
use app\Modules\Identity\Model\User;
use app\Modules\Identity\Presenter\AuthorPresenter;
use PHPUnit\Framework\TestCase;

final class AuthorPresenterTest extends TestCase
{
    public function testPersonaAuthorAndUnrevealedPeerHaveExactPublicFields(): void
    {
        $persona = $this->persona();
        $this->assertSame([
            'mode' => 'PERSONA',
            'scoped_token' => 'a1b2c3d4e5f67890',
            'display_name' => '雾中人',
            'avatar_code' => 'fox',
            'mood_tag' => null,
            'is_op' => false,
        ], AuthorPresenter::renderPersona($persona, 'a1b2c3d4e5f67890'));
        $this->assertSame([
            'mode' => 'PERSONA', 'display_name' => '雾中人', 'avatar_code' => 'fox', 'mood_tag' => null,
        ], AuthorPresenter::renderConversationPeer(false, $this->realUser(), $persona));
    }

    public function testMissingPersonaAuthorAndUnrevealedPeerKeepOnlyPublicFields(): void
    {
        $this->assertSame([
            'mode' => 'PERSONA',
            'scoped_token' => 'a1b2c3d4e5f67890',
            'display_name' => '已注销用户',
            'avatar_code' => null,
            'mood_tag' => null,
            'is_op' => true,
        ], AuthorPresenter::renderPersona(null, 'a1b2c3d4e5f67890', true));
        $this->assertSame([
            'mode' => 'PERSONA', 'display_name' => '已注销用户', 'avatar_code' => null, 'mood_tag' => null,
        ], AuthorPresenter::renderConversationPeer(false, $this->realUser(), null));
    }

    public function testRealAuthorAndRevealedPeerHaveExactPublicFields(): void
    {
        $user = $this->realUser();
        $real = ['mode' => 'REAL', 'user_id' => 'real-user-id', 'display_name' => '真身昵称', 'avatar_url' => null];
        $this->assertSame($real + ['is_guardian' => false], AuthorPresenter::renderReal($user));
        $this->assertSame($real + ['is_guardian' => true], AuthorPresenter::renderReal($user, true));
        $user->is_guardian = false;
        $this->assertSame($real + ['is_guardian' => false], AuthorPresenter::renderReal($user, true));
        $this->assertSame($real, AuthorPresenter::renderConversationPeer(true, $user, $this->persona()));
    }

    public function testDeletedRealAuthorAndRevealedPeerHaveNoIdentifyingFields(): void
    {
        $deleted = ['mode' => 'REAL', 'user_id' => null, 'display_name' => '已注销用户', 'avatar_url' => null];
        $this->assertSame($deleted + ['is_guardian' => false], AuthorPresenter::renderReal(null, true));
        $this->assertSame($deleted, AuthorPresenter::renderConversationPeer(true, null, $this->persona()));
    }

    private function persona(): Persona
    {
        return (new Persona())->setRawAttributes([
            'id' => 'global-persona-id',
            'persona_id' => 'global-persona-id',
            'user_id' => 'real-user-id',
            'alias_name' => '雾中人',
            'avatar_code' => 'fox',
            'mood_tag' => null,
            'is_deleted' => true,
            'is_ephemeral' => true,
            'created_at' => '2026-11-21T00:00:00Z',
        ]);
    }

    private function realUser(): User
    {
        return new User([
            'id' => 'real-user-id', 'nickname' => '真身昵称', 'avatar_key' => 'real-avatar',
            'trust_score' => 58, 'is_guardian' => true,
        ]);
    }
}
