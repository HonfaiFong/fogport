<?php

declare(strict_types=1);

namespace tests\Feature\Identity;

use app\exception\ErrorCode;
use app\Modules\Identity\Model\Persona;
use app\Modules\Identity\Service\PersonaService;
use app\support\UuidV7;

final class PersonaTest extends IdentityTestCase
{
    public function testOnlyActiveResidentPersonasCountTowardLimitAndAppearInOrder(): void
    {
        $userId = $this->registerVia()['user']['id'];
        $otherId = $this->registerVia('wechat', 'bob')['user']['id'];
        $this->personas->create($otherId, '其他用户', null, null);
        $first = $this->personas->create($userId, '  第一张  ', 'fox', null);
        $this->assertSame(['id', 'alias_name', 'avatar_code', 'mood_tag', 'is_ephemeral', 'created_at'], array_keys($first));
        $this->assertSame('第一张', $first['alias_name']);
        $this->assertFalse($first['is_ephemeral']);
        for ($i = 2; $i <= 5; $i++) {
            $this->personas->create($userId, "分身$i", null, null);
        }

        $this->assertBusinessError(
            fn () => $this->personas->create($userId, '超出上限', null, null),
            ErrorCode::PERSONA_LIMIT_EXCEEDED, 400,
        );
        $ephemeral = $this->personas->create($userId, '一次性', null, null, true);
        $this->assertTrue($ephemeral['is_ephemeral']);
        $this->personas->assertOwned($userId, $ephemeral['id']);
        $this->assertSame(['第一张', '分身2', '分身3', '分身4', '分身5'], array_column($this->personas->listForUser($userId), 'alias_name'));

        $this->personas->delete($userId, $first['id']);
        $this->assertTrue(Persona::query()->findOrFail($first['id'])->is_deleted);
        $replacement = $this->personas->create($userId, '替补', null, null);
        $this->assertSame($replacement['id'], $this->personas->listForUser($userId)[4]['id']);
        $this->assertBusinessError(
            fn () => (new PersonaService(1))->create($otherId, '不可新增', null, null),
            ErrorCode::PERSONA_LIMIT_EXCEEDED, 400,
        );
    }

    public function testOnlyOwnerCanUseUpdateOrSoftDeleteAnActivePersona(): void
    {
        $userId = $this->registerVia()['user']['id'];
        $otherId = $this->registerVia('wechat', 'bob')['user']['id'];
        $personaId = $this->personas->create($userId, '本人的分身', 'fox', 'calm')['id'];

        foreach ([[$otherId, $personaId], [$userId, 'bad-uuid'], [$userId, 'urn:uuid:' . $personaId], [$userId, UuidV7::generate()]] as [$actor, $target]) {
            $this->assertBusinessError(fn () => $this->personas->assertOwned($actor, $target), ErrorCode::PERSONA_NOT_FOUND, 404);
            $this->assertBusinessError(fn () => $this->personas->update($actor, $target, ['alias_name' => '越权']), ErrorCode::PERSONA_NOT_FOUND, 404);
            $this->assertBusinessError(fn () => $this->personas->delete($actor, $target), ErrorCode::PERSONA_NOT_FOUND, 404);
        }

        $updated = $this->personas->update($userId, $personaId, ['alias_name' => '新昵称', 'mood_tag' => null]);
        $this->assertSame('新昵称', $updated['alias_name']);
        $this->assertSame('fox', $updated['avatar_code']);
        $this->assertNull($updated['mood_tag']);
        $this->personas->assertOwned($userId, $personaId);

        $this->personas->delete($userId, $personaId);
        $this->assertBusinessError(fn () => $this->personas->assertOwned($userId, $personaId), ErrorCode::PERSONA_NOT_FOUND, 404);
        $this->assertBusinessError(fn () => $this->personas->update($userId, $personaId, []), ErrorCode::PERSONA_NOT_FOUND, 404);
        $this->assertBusinessError(fn () => $this->personas->delete($userId, $personaId), ErrorCode::PERSONA_NOT_FOUND, 404);
    }

    public function testAliasMustHaveVisibleTextAndFitTheColumn(): void
    {
        $userId = $this->registerVia()['user']['id'];
        foreach (['', '　 ', "\u{200B}", "雾\x00港", str_repeat('雾', 33)] as $invalid) {
            $this->assertBusinessError(
                fn () => $this->personas->create($userId, $invalid, null, null),
                ErrorCode::INVALID_PARAM, 400,
            );
        }
        $alias = str_repeat('雾', 32);
        $this->assertSame($alias, $this->personas->create($userId, $alias, null, null)['alias_name']);
    }
}
