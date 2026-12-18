<?php

declare(strict_types=1);

namespace tests\Feature\Can;

use app\exception\ErrorCode;
use app\Modules\Can\Model\Can;
use app\Modules\Can\Model\CanLike;
use app\Modules\Can\Model\Comment;
use app\Modules\Identity\Model\User;
use app\Modules\Identity\Service\TicketStore;
use app\Modules\Notification\Model\Notification;
use app\support\KeysetCursor;
use app\support\UuidV7;
use Illuminate\Support\Facades\DB;
use tests\Support\HttpResponse;
use tests\Support\IdentityTestApp;
use Throwable;

/**
 * 个人中心本人内容只读接口（M7）完整集成契约（真实 PostgreSQL + Redis + HttpKernel 路由 / 中间件 / 控制器栈）：
 * - 鉴权、归属、参数白名单、limit/cursor 边界、跨域/跨账号游标与旧接口回归；
 * - 跨海验收故事、真身/常驻分身/一次性分身、楼主与非楼主、同罐多评、更名/软删分身与隐私隔离；
 * - 父罐可见性、双向拉黑与解除、本人评论折叠/删除、引用折叠/删除/拉黑及账号注销；
 * - 三类倒序 keyset 分页、同微秒排序、并发增删、前置不可见记录与 LikeService 微秒/历史兼容；
 * - N+1 常数查询验证与只读零副作用；
 * - 删罐、取消与重赞、M6 通知去重/已读联动及详情实时鉴权。
 */
final class MyContentApiTest extends CanTestCase
{
    public function testAuthBoundaryValidationCrossUserCursorsAndLegacyRouteRegression(): void
    {
        $this->makeSea(1);
        $alice = $this->makeCanUser('me-auth-alice');
        $bob = $this->makeCanUser('me-auth-bob');

        // 1) 未登录访问三条路径全部 401
        foreach (['/v1/me/cans', '/v1/me/comments', '/v1/me/likes'] as $path) {
            $resp = $this->kernel()->request('GET', $path);
            $this->assertSame(401, $resp->status(), "$path 未登录应返回 401");
        }

        // 2) 封禁账号访问三条路径全部 403 ACCOUNT_BANNED
        $banned = $this->makeCanUser('me-auth-banned');
        DB::table('users')->where('id', $banned['id'])->update(['status' => User::STATUS_BANNED]);
        foreach (['/v1/me/cans', '/v1/me/comments', '/v1/me/likes'] as $path) {
            $resp = $this->getRaw($banned, $path);
            $this->assertSame(403, $resp->status(), "$path 封禁账号应 403: " . $resp->rawBody());
            $this->assertSame(ErrorCode::ACCOUNT_BANNED, $resp->json()['code']);
        }

        // 3) 合法空页：200 且仅返回 items / next_cursor（无总数）
        foreach (['/v1/me/cans', '/v1/me/comments', '/v1/me/likes'] as $path) {
            $data = $this->getJsonData($alice, $path);
            $this->assertSame(['items' => [], 'next_cursor' => null], $data);
            $this->assertArrayNotHasKey('total', $data);
            // 空串游标按缺省处理，limit=1 与 limit=50 均合法
            $this->assertSame(['items' => [], 'next_cursor' => null], $this->getJsonData($alice, "$path?cursor="));
            $this->assertSame(['items' => [], 'next_cursor' => null], $this->getJsonData($alice, "$path?limit=1"));
            $this->assertSame(['items' => [], 'next_cursor' => null], $this->getJsonData($alice, "$path?limit=50"));
        }

        // 4) 未知参数、limit 越界 / 非整数 / 空串、数组参数一律 400 INVALID_PARAM
        $badQueries = [
            'user_id=' . $bob['id'],
            'author_user_id=' . $bob['id'],
            'persona_id=' . UuidV7::generate(),
            'sea_id=1',
            'sort=created_at',
            'order=asc',
            'limit=0',
            'limit=-1',
            'limit=51',
            'limit=abc',
            'limit=1.5',
            'limit=',
            'limit[]=10',
            'cursor[]=abc',
        ];
        foreach (['/v1/me/cans', '/v1/me/comments', '/v1/me/likes'] as $path) {
            foreach ($badQueries as $query) {
                $resp = $this->getRaw($alice, "$path?$query");
                $this->assertSame(400, $resp->status(), "$path?$query 应 400: " . $resp->rawBody());
                $this->assertSame(ErrorCode::INVALID_PARAM, $resp->json()['code']);
            }
        }

        // 5) 构造数据以生成三条列表的合法游标，并验证损坏游标、跨账号与跨标签复用
        $can1 = $this->createCanViaHttp($alice, ['content' => '甲的第一只罐']);
        $can2 = $this->createCanViaHttp($alice, ['content' => '甲的第二只罐']);
        $comment1 = $this->commentViaHttp($alice, $can1['id'], ['content' => '评论一']);
        $comment2 = $this->commentViaHttp($alice, $can2['id'], ['content' => '评论二']);
        $this->likeViaHttp($alice, $can1['id']);
        $this->likeViaHttp($alice, $can2['id']);

        $cansCursor = $this->getJsonData($alice, '/v1/me/cans?limit=1')['next_cursor'];
        $commentsCursor = $this->getJsonData($alice, '/v1/me/comments?limit=1')['next_cursor'];
        $likesCursor = $this->getJsonData($alice, '/v1/me/likes?limit=1')['next_cursor'];
        $this->assertIsString($cansCursor);
        $this->assertIsString($commentsCursor);
        $this->assertIsString($likesCursor);

        // 游标 payload 不得含明文账号 UUID
        foreach ([$cansCursor, $commentsCursor, $likesCursor] as $encoded) {
            $decoded = base64_decode(strtr($encoded, '-_', '+/'), true);
            $this->assertIsString($decoded);
            $this->assertStringNotContainsString($alice['id'], strtolower($decoded), '游标不得携带明文账号');
        }

        // 损坏游标、缺域游标、假日期、超大偏移一律 400
        $corruptCursors = [
            'not-valid-base64!!!',
            rtrim(strtr(base64_encode('not-json'), '+/', '-_'), '='),
            rtrim(strtr(base64_encode('"scalar"'), '+/', '-_'), '='),
            KeysetCursor::encode('2026-12-14T08:00:00.000000+00:00', $can1['id']), // 缺域
            rtrim(strtr(base64_encode(json_encode([
                't' => '2026-02-31T08:00:00+00:00',
                'id' => $can1['id'],
                's' => 'me:cans:' . substr(hash('sha256', $alice['id']), 0, 16),
            ], JSON_THROW_ON_ERROR)), '+/', '-_'), '='),
            rtrim(strtr(base64_encode(json_encode([
                't' => '2026-12-14T08:00:00+15:00',
                'id' => $can1['id'],
                's' => 'me:cans:' . substr(hash('sha256', $alice['id']), 0, 16),
            ], JSON_THROW_ON_ERROR)), '+/', '-_'), '='),
        ];
        foreach (['/v1/me/cans', '/v1/me/comments', '/v1/me/likes'] as $path) {
            foreach ($corruptCursors as $badCursor) {
                $resp = $this->getRaw($alice, "$path?cursor=" . urlencode($badCursor));
                $this->assertSame(400, $resp->status(), "$path 损坏游标应 400: " . $resp->rawBody());
                $this->assertSame(ErrorCode::INVALID_PARAM, $resp->json()['code']);
            }
        }

        // 跨账号复用游标 400，且乙读取自身三条列表均为空（无权代查甲）
        foreach ([
            ['/v1/me/cans', $cansCursor],
            ['/v1/me/comments', $commentsCursor],
            ['/v1/me/likes', $likesCursor],
        ] as [$path, $aliceCursor]) {
            $this->assertSame(['items' => [], 'next_cursor' => null], $this->getJsonData($bob, $path));
            $crossUser = $this->getRaw($bob, "$path?cursor=" . urlencode($aliceCursor));
            $this->assertSame(400, $crossUser->status(), "$path 跨账号游标应 400");
            $this->assertSame(ErrorCode::INVALID_PARAM, $crossUser->json()['code']);
        }

        // 跨标签复用游标 & 海列表游标混用全部 400
        $seaCursor = $this->getJsonData($alice, '/v1/cans?sea_id=1&limit=1')['next_cursor'];
        $this->assertIsString($seaCursor);
        foreach ([
            ['/v1/me/cans', $commentsCursor],
            ['/v1/me/cans', $likesCursor],
            ['/v1/me/cans', $seaCursor],
            ['/v1/me/comments', $cansCursor],
            ['/v1/me/comments', $likesCursor],
            ['/v1/me/likes', $cansCursor],
            ['/v1/me/likes', $commentsCursor],
        ] as [$path, $wrongScopeCursor]) {
            $resp = $this->getRaw($alice, "$path?cursor=" . urlencode($wrongScopeCursor));
            $this->assertSame(400, $resp->status(), "$path 跨域游标应 400");
            $this->assertSame(ErrorCode::INVALID_PARAM, $resp->json()['code']);
        }

        // 6) 旧接口回归：/v1/me、/v1/me/identities、/v1/cans?sea_id=、/v1/cans/{id}/comments（旧→新）
        $meResp = $this->getRaw($alice, '/v1/me');
        $this->assertSame(200, $meResp->status(), $meResp->rawBody());
        $this->assertSame($alice['id'], $meResp->json()['data']['id']);

        $identitiesResp = $this->getRaw($alice, '/v1/me/identities');
        $this->assertSame(200, $identitiesResp->status(), $identitiesResp->rawBody());
        $this->assertCount(1, $identitiesResp->json()['data']);

        $seaList = $this->getJsonData($alice, '/v1/cans?sea_id=1');
        $this->assertCount(2, $seaList['items']);
        $this->assertSame([$can2['id'], $can1['id']], array_column($seaList['items'], 'id'));

        $comment3 = $this->commentViaHttp($bob, $can1['id'], ['content' => '乙的后评论']);
        $canComments = $this->getJsonData($alice, "/v1/cans/{$can1['id']}/comments");
        $this->assertSame([$comment1['id'], $comment3['id']], array_column($canComments['items'], 'id'), '单罐评论仍按旧→新排序');
        $this->assertNotSame('', $comment2['id']);
    }

    public function testCrossSeaAcceptanceStoryAndIdentityIsolationAcrossCans(): void
    {
        $this->makeSea(1);
        $this->makeSea(2);

        $alice = $this->makeCanUser('me-story-alice');
        $bob = $this->makeCanUser('me-story-bob');
        DB::table('users')->where('id', $alice['id'])->update(['is_guardian' => true]);

        $permPersona = $this->personas->create($alice['id'], '海风', 'av-1', '平静');
        $ephemeralPersona = $this->personas->create($alice['id'], '一次性漂流瓶', 'av-9', '秘密', true);

        // 验收故事：A 真身海 1 公开罐（开守护）、常驻分身海 2 私密罐、一次性分身海 1 公开罐
        $realCan = $this->createCanViaHttp($alice, [
            'sea_id' => 1,
            'content' => '海1真身公开罐',
            'identity_mode' => 'REAL',
            'show_guardian' => true,
        ]);
        $privatePersonaCan = $this->createCanViaHttp($alice, [
            'sea_id' => 2,
            'content' => '海2分身私密罐',
            'identity_mode' => 'PERSONA',
            'persona_id' => $permPersona['id'],
            'visibility' => 'PRIVATE',
        ]);
        $ephemeralCan = $this->createCanViaHttp($alice, [
            'sea_id' => 1,
            'content' => '海1一次性分身公开罐',
            'identity_mode' => 'PERSONA',
            'persona_id' => $ephemeralPersona['id'],
        ]);

        // B 的旧罐（正文超过 80 个多字节 Unicode 字符，含 HTML 特殊字符，检验纯文本 80 字符截断不拼 HTML）
        $longParentContent = str_repeat('潮', 78) . '<b>海浪测试尾巴' . str_repeat('风', 20);
        $bobOldCan = $this->createCanViaHttp($bob, [
            'sea_id' => 2,
            'content' => $longParentContent,
            'identity_mode' => 'REAL',
        ]);
        $bobOtherCan = $this->createCanViaHttp($bob, [
            'sea_id' => 1,
            'content' => '乙的另一只罐',
            'identity_mode' => 'REAL',
        ]);

        // A 在不同罐以不同身份评论：
        // - 在 B 的旧罐以常驻分身评论两条（同罐多条不合并，非楼主 is_op=false）
        $cOnBob1 = $this->commentViaHttp($alice, $bobOldCan['id'], [
            'content' => '常驻分身评乙第一条',
            'identity_mode' => 'PERSONA',
            'persona_id' => $permPersona['id'],
        ]);
        $cOnBob2 = $this->commentViaHttp($alice, $bobOldCan['id'], [
            'content' => '常驻分身评乙第二条',
            'identity_mode' => 'PERSONA',
            'persona_id' => $permPersona['id'],
            'reply_to_id' => $cOnBob1['id'],
        ]);
        // - 在自己私密分身罐下以楼主身份评论（is_op=true，且 scoped_token 与 B 的罐不同）
        $cOnOwnPersona = $this->commentViaHttp($alice, $privatePersonaCan['id'], [
            'content' => '楼主自己在分身罐补充',
            'identity_mode' => 'PERSONA',
            'persona_id' => $permPersona['id'],
        ]);
        // - 在 B 的另一只罐以真身评论（真身评论固定关闭守护标识 is_guardian=false）
        $cRealOnBob = $this->commentViaHttp($alice, $bobOtherCan['id'], [
            'content' => '真身评乙',
            'identity_mode' => 'REAL',
        ]);
        // - 在自己一次性分身罐下评论（is_op=true）
        $cOnEphemeral = $this->commentViaHttp($alice, $ephemeralCan['id'], [
            'content' => '一次性分身楼主自评',
            'identity_mode' => 'PERSONA',
            'persona_id' => $ephemeralPersona['id'],
        ]);

        // A 给 B 的旧罐共鸣
        $this->likeViaHttp($alice, $bobOldCan['id']);

        // 模拟 A 换设备重新登录
        $relogin = $this->loginVia('wechat', 'me-story-alice');
        $aliceNew = ['id' => $alice['id'], 'token' => $relogin['access_token']];

        // 1) /v1/me/cans：跨海返回 3 条，私密显示 PRIVATE，真身带守护，分身六字段白名单零泄露且令牌跨罐隔离
        $myCans = $this->getJsonData($aliceNew, '/v1/me/cans');
        $this->assertCount(3, $myCans['items']);
        $cansById = array_column($myCans['items'], null, 'id');
        $this->assertSame('PUBLIC', $cansById[$realCan['id']]['visibility']);
        $this->assertTrue($cansById[$realCan['id']]['author']['is_guardian']);
        $this->assertSame(1, $cansById[$realCan['id']]['sea_id']);

        $privView = $cansById[$privatePersonaCan['id']];
        $this->assertSame('PRIVATE', $privView['visibility']);
        $this->assertSame(2, $privView['sea_id']);
        $this->assertSame(['mode', 'scoped_token', 'display_name', 'avatar_code', 'mood_tag', 'is_op'], array_keys($privView['author']));
        $this->assertTrue($privView['author']['is_op']);
        $this->assertSame('海风', $privView['author']['display_name']);
        $this->assertSame($this->expectedScopedToken($privatePersonaCan['id'], $alice['id']), $privView['author']['scoped_token']);
        $this->assertStringNotContainsString($alice['id'], json_encode($privView['author'], JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString($permPersona['id'], json_encode($privView['author'], JSON_THROW_ON_ERROR));

        $ephView = $cansById[$ephemeralCan['id']];
        $this->assertSame('一次性漂流瓶', $ephView['author']['display_name']);
        $this->assertNotSame($privView['author']['scoped_token'], $ephView['author']['scoped_token'], '不同罐 scoped_token 不可串用');

        // 2) /v1/me/comments：5 条不合并，分身/真身/楼主标识与单罐详情一致，父罐摘要 80 字纯文本
        $myComments = $this->getJsonData($aliceNew, '/v1/me/comments');
        $this->assertCount(5, $myComments['items']);
        $commentsById = [];
        foreach ($myComments['items'] as $entry) {
            $this->assertSame(['comment', 'can'], array_keys($entry));
            $this->assertSame(['id', 'sea_id', 'content_preview'], array_keys($entry['can']));
            $commentsById[$entry['comment']['id']] = $entry;
        }

        // B 的旧罐两条评论同罐不合并，均 is_op=false 且同罐 scoped_token 一致，但与 A 私密罐不同
        $this->assertFalse($commentsById[$cOnBob1['id']]['comment']['author']['is_op']);
        $this->assertFalse($commentsById[$cOnBob2['id']]['comment']['author']['is_op']);
        $this->assertSame($cOnBob1['id'], $commentsById[$cOnBob2['id']]['comment']['reply_to_id']);
        $bobCanToken = $commentsById[$cOnBob1['id']]['comment']['author']['scoped_token'];
        $this->assertSame($bobCanToken, $commentsById[$cOnBob2['id']]['comment']['author']['scoped_token']);
        $this->assertSame($this->expectedScopedToken($bobOldCan['id'], $alice['id']), $bobCanToken);
        $this->assertSame(
            mb_substr($longParentContent, 0, 80, 'UTF-8'),
            $commentsById[$cOnBob1['id']]['can']['content_preview'],
        );
        $this->assertSame(80, mb_strlen($commentsById[$cOnBob1['id']]['can']['content_preview'], 'UTF-8'));
        $this->assertSame(2, $commentsById[$cOnBob1['id']]['can']['sea_id']);
        $this->assertStringNotContainsString($alice['id'], json_encode($commentsById[$cOnBob1['id']]['comment']['author'], JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString($permPersona['id'], json_encode($commentsById[$cOnBob1['id']]['comment']['author'], JSON_THROW_ON_ERROR));

        // 自己私密分身罐下的评论 is_op=true，且与单罐评论接口一致
        $ownCanCommentItem = $commentsById[$cOnOwnPersona['id']]['comment'];
        $this->assertTrue($ownCanCommentItem['author']['is_op']);
        $this->assertNotSame($bobCanToken, $ownCanCommentItem['author']['scoped_token']);
        $detailComments = $this->getJsonData($aliceNew, "/v1/cans/{$privatePersonaCan['id']}/comments")['items'];
        $this->assertSame($detailComments[0]['author'], $ownCanCommentItem['author']);

        // 真身评论固定关闭守护标识；一次性分身评论 is_op=true
        $this->assertSame('REAL', $commentsById[$cRealOnBob['id']]['comment']['author']['mode']);
        $this->assertFalse($commentsById[$cRealOnBob['id']]['comment']['author']['is_guardian']);
        $this->assertTrue($commentsById[$cOnEphemeral['id']]['comment']['author']['is_op']);
        $this->assertSame('一次性漂流瓶', $commentsById[$cOnEphemeral['id']]['comment']['author']['display_name']);

        // 3) 分身更名即时生效，软删除后仍保留历史展示
        $this->personas->update($alice['id'], $permPersona['id'], ['alias_name' => '晚风']);
        $afterRenameCans = array_column($this->getJsonData($aliceNew, '/v1/me/cans')['items'], null, 'id');
        $this->assertSame('晚风', $afterRenameCans[$privatePersonaCan['id']]['author']['display_name']);
        $afterRenameComments = $this->getJsonData($aliceNew, '/v1/me/comments')['items'];
        $renamedById = [];
        foreach ($afterRenameComments as $row) {
            $renamedById[$row['comment']['id']] = $row['comment'];
        }
        $this->assertSame('晚风', $renamedById[$cOnBob1['id']]['author']['display_name']);

        $this->personas->delete($alice['id'], $permPersona['id']);
        $afterSoftDelCans = array_column($this->getJsonData($aliceNew, '/v1/me/cans')['items'], null, 'id');
        $this->assertSame('晚风', $afterSoftDelCans[$privatePersonaCan['id']]['author']['display_name']);

        // 4) B 看不到 A 的私密罐，B 删除原罐后 A 刷新评论与共鸣页都不再出现该罐
        $this->assertSame(404, $this->getRaw($bob, "/v1/cans/{$privatePersonaCan['id']}")->status());
        $this->assertCount(1, $this->getJsonData($aliceNew, '/v1/me/likes')['items']);

        $this->deleteCanViaHttp($bob, $bobOldCan['id']);
        $this->assertSame([], $this->getJsonData($aliceNew, '/v1/me/likes')['items']);
        $remainingCanIds = array_column(array_column($this->getJsonData($aliceNew, '/v1/me/comments')['items'], 'can'), 'id');
        $this->assertNotContains($bobOldCan['id'], $remainingCanIds);
    }

    public function testVisibilityBlocksFoldedDeletedRepliesAndAccountDeletion(): void
    {
        $this->makeSea(1);
        $alice = $this->makeCanUser('me-vis-alice');
        $bob = $this->makeCanUser('me-vis-bob');
        $carol = $this->makeCanUser('me-vis-carol');
        $dave = $this->makeCanUser('me-vis-dave');

        // A 自己的四种可见性罐头：PUBLIC / PRIVATE / SHADOW_HIDDEN / DELETED
        $alicePublic = $this->createCanViaHttp($alice, ['content' => '甲公开']);
        $alicePrivate = $this->createCanViaHttp($alice, ['content' => '甲私密', 'visibility' => 'PRIVATE']);
        $aliceShadow = $this->createCanViaHttp($alice, ['content' => '甲暗隐藏']);
        $this->setVisibility($aliceShadow['id'], Can::VISIBILITY_SHADOW_HIDDEN);
        $aliceDeleted = $this->createCanViaHttp($alice, ['content' => '甲已删除']);
        $this->setVisibility($aliceDeleted['id'], Can::VISIBILITY_DELETED);

        $myCans = array_column($this->getJsonData($alice, '/v1/me/cans')['items'], null, 'id');
        $this->assertArrayHasKey($alicePublic['id'], $myCans);
        $this->assertSame('PRIVATE', $myCans[$alicePrivate['id']]['visibility']);
        $this->assertSame('PUBLIC', $myCans[$aliceShadow['id']]['visibility'], '本人暗隐藏出站映射为 PUBLIC');
        $this->assertArrayNotHasKey($aliceDeleted['id'], $myCans, '已删除罐头必须排除');

        // 他人罐头：B 公开、B 暗隐藏、C 公开（用于引用与拉黑测试）、D 公开（后续注销）
        $bobPublic = $this->createCanViaHttp($bob, ['content' => '乙公开']);
        $bobShadow = $this->createCanViaHttp($bob, ['content' => '乙暗隐藏']);
        $carolPublic = $this->createCanViaHttp($carol, ['content' => '丙公开']);
        $davePublic = $this->createCanViaHttp($dave, ['content' => '丁公开']);

        // A 评论并点赞本人私密/暗隐藏、乙公开、乙暗隐藏（先正常写再暗隐藏）、丙公开、丁公开
        $cOwnPriv = $this->commentViaHttp($alice, $alicePrivate['id'], ['content' => '评自己私密']);
        $cOwnShadow = $this->commentViaHttp($alice, $aliceShadow['id'], ['content' => '评自己暗隐藏']);
        $cBobPub = $this->commentViaHttp($alice, $bobPublic['id'], ['content' => '评乙公开']);
        $cBobShadow = $this->commentViaHttp($alice, $bobShadow['id'], ['content' => '评乙暗隐藏']);
        $this->likeViaHttp($alice, $alicePrivate['id']);
        $this->likeViaHttp($alice, $aliceShadow['id']);
        $this->likeViaHttp($alice, $bobPublic['id']);
        $this->likeViaHttp($alice, $bobShadow['id']);
        $this->likeViaHttp($alice, $davePublic['id']);
        $this->setVisibility($bobShadow['id'], Can::VISIBILITY_SHADOW_HIDDEN);

        // 在丙公开罐构造：正常引用、引用折叠、引用已删、引用被拉黑作者，以及 A 本人折叠/已删评论
        $carolNormal = $this->commentViaHttp($carol, $carolPublic['id'], ['content' => '丙正常']);
        $carolFoldedTarget = $this->commentViaHttp($carol, $carolPublic['id'], ['content' => '丙将折叠']);
        $carolDeletedTarget = $this->commentViaHttp($carol, $carolPublic['id'], ['content' => '丙将删除']);
        $bobReplyTarget = $this->commentViaHttp($bob, $carolPublic['id'], ['content' => '乙在丙罐留言']);

        $cReplyNormal = $this->commentViaHttp($alice, $carolPublic['id'], ['content' => '回丙正常', 'reply_to_id' => $carolNormal['id']]);
        $cReplyToFolded = $this->commentViaHttp($alice, $carolPublic['id'], ['content' => '回丙折叠', 'reply_to_id' => $carolFoldedTarget['id']]);
        $cReplyToDeleted = $this->commentViaHttp($alice, $carolPublic['id'], ['content' => '回丙删除', 'reply_to_id' => $carolDeletedTarget['id']]);
        $cReplyToBob = $this->commentViaHttp($alice, $carolPublic['id'], ['content' => '回乙留言', 'reply_to_id' => $bobReplyTarget['id']]);
        $cOwnFolded = $this->commentViaHttp($alice, $carolPublic['id'], ['content' => '甲自己将折叠']);
        $cOwnDeleted = $this->commentViaHttp($alice, $carolPublic['id'], ['content' => '甲自己将删除']);

        DB::table('comments')->where('id', $carolFoldedTarget['id'])->update(['status' => Comment::STATUS_FOLDED]);
        DB::table('comments')->where('id', $carolDeletedTarget['id'])->update(['status' => Comment::STATUS_DELETED]);
        DB::table('comments')->where('id', $cOwnFolded['id'])->update(['status' => Comment::STATUS_FOLDED]);
        DB::table('comments')->where('id', $cOwnDeleted['id'])->update(['status' => Comment::STATUS_DELETED]);

        // 1) 未拉黑时核对可见性与占位/引用裁剪
        $commentsMap = $this->indexMyCommentsById($alice);
        $this->assertArrayHasKey($cOwnPriv['id'], $commentsMap);
        $this->assertArrayHasKey($cOwnShadow['id'], $commentsMap);
        $this->assertArrayHasKey($cBobPub['id'], $commentsMap);
        $this->assertArrayNotHasKey($cBobShadow['id'], $commentsMap, '他人暗隐藏父罐必须整项排除');
        $this->assertArrayNotHasKey($cOwnDeleted['id'], $commentsMap, '本人已删评论必须排除');

        // 本人折叠评论保留占位
        $foldedItem = $commentsMap[$cOwnFolded['id']];
        $this->assertSame(Comment::STATUS_FOLDED, $foldedItem['comment']['status']);
        $this->assertNull($foldedItem['comment']['content']);
        $this->assertNull($foldedItem['comment']['author']);
        $this->assertSame($carolPublic['id'], $foldedItem['can']['id']);

        // 引用裁剪：正常保留，折叠/删除归 null
        $this->assertSame($carolNormal['id'], $commentsMap[$cReplyNormal['id']]['comment']['reply_to_id']);
        $this->assertNull($commentsMap[$cReplyToFolded['id']]['comment']['reply_to_id']);
        $this->assertNull($commentsMap[$cReplyToDeleted['id']]['comment']['reply_to_id']);
        $this->assertSame($bobReplyTarget['id'], $commentsMap[$cReplyToBob['id']]['comment']['reply_to_id']);

        $likedCanIds = array_column(array_column($this->getJsonData($alice, '/v1/me/likes')['items'], 'can'), 'id');
        $this->assertContains($alicePrivate['id'], $likedCanIds);
        $this->assertContains($aliceShadow['id'], $likedCanIds);
        $this->assertContains($bobPublic['id'], $likedCanIds);
        $this->assertNotContains($bobShadow['id'], $likedCanIds, '他人暗隐藏父罐不出现在我的共鸣');

        // 2) A 拉黑 B：B 的罐整项排除，C 罐中引用 B 的评论仅清除 reply_to_id；解封恢复
        $blockAB = $this->blocks->blockUsersInternal($alice['id'], $bob['id'], 'USER', '测试用户');
        $afterBlockComments = $this->indexMyCommentsById($alice);
        $this->assertArrayNotHasKey($cBobPub['id'], $afterBlockComments);
        $this->assertArrayHasKey($cReplyToBob['id'], $afterBlockComments);
        $this->assertNull($afterBlockComments[$cReplyToBob['id']]['comment']['reply_to_id'], '引用作者被拉黑仅清除 reply_to_id');
        $this->assertNotContains($bobPublic['id'], array_column(array_column($this->getJsonData($alice, '/v1/me/likes')['items'], 'can'), 'id'));

        $this->blocks->unblock($alice['id'], $blockAB['id']);
        $afterUnblock = $this->indexMyCommentsById($alice);
        $this->assertArrayHasKey($cBobPub['id'], $afterUnblock);
        $this->assertSame($bobReplyTarget['id'], $afterUnblock[$cReplyToBob['id']]['comment']['reply_to_id']);
        $this->assertContains($bobPublic['id'], array_column(array_column($this->getJsonData($alice, '/v1/me/likes')['items'], 'can'), 'id'));

        // 3) 反向拉黑（B 拉黑 A）：同样生效并可解除恢复
        $blockBA = $this->blocks->blockUsersInternal($bob['id'], $alice['id'], 'USER', '测试用户');
        $afterRevBlock = $this->indexMyCommentsById($alice);
        $this->assertArrayNotHasKey($cBobPub['id'], $afterRevBlock);
        $this->assertNull($afterRevBlock[$cReplyToBob['id']]['comment']['reply_to_id']);
        $this->assertNotContains($bobPublic['id'], array_column(array_column($this->getJsonData($alice, '/v1/me/likes')['items'], 'can'), 'id'));
        $this->blocks->unblock($bob['id'], $blockBA['id']);

        // 4) 账号注销：D 注销后历史罐头在 A 的共鸣页按 Identity 约定展示「已注销用户」，D 旧会话访问三条接口均 401
        $daveSid = $this->sidOf($dave['session']);
        $daveReauth = $this->reauthTicket($dave['session'], 'wechat', 'me-vis-dave', TicketStore::ACTION_DELETE);
        $this->account->delete($dave['id'], $daveSid, $daveReauth);
        $this->expireDeletionPeriod();

        foreach (['/v1/me/cans', '/v1/me/comments', '/v1/me/likes'] as $path) {
            $this->assertSame(401, $this->getRaw($dave, $path)->status(), "注销后旧会话调用 $path 应 401");
        }
        $likesAfterDel = [];
        foreach ($this->getJsonData($alice, '/v1/me/likes')['items'] as $item) {
            $likesAfterDel[$item['can']['id']] = $item['can'];
        }
        $this->assertArrayHasKey($davePublic['id'], $likesAfterDel);
        $this->assertSame('已注销用户', $likesAfterDel[$davePublic['id']]['author']['display_name']);
        $this->assertNull($likesAfterDel[$davePublic['id']]['author']['user_id']);
    }

    public function testKeysetPaginationSameMicrosecondOrderingDynamicChangesAndLikeTimestamps(): void
    {
        $this->makeSea(1);
        $alice = $this->makeCanUser('me-page-alice');
        $bob = $this->makeCanUser('me-page-bob');

        // 1) 共鸣排序按 can_likes.created_at 倒序（先赞新罐后赞旧罐 → 旧罐在前），并验证微秒写入与历史秒级兼容
        $olderCan = $this->createCanViaHttp($bob, ['content' => '旧罐']);
        DB::table('cans')->where('id', $olderCan['id'])->update(['created_at' => '2026-12-10 08:00:00.000000+00']);
        $newerCan = $this->createCanViaHttp($bob, ['content' => '新罐']);
        DB::table('cans')->where('id', $newerCan['id'])->update(['created_at' => '2026-12-13 08:00:00.000000+00']);
        $histCan = $this->createCanViaHttp($bob, ['content' => '历史共鸣罐']);

        // 模拟历史版本无微秒精度（整秒）的 can_likes 行，验证新模型与接口完整兼容
        DB::table('can_likes')->insert([
            'can_id' => $histCan['id'],
            'user_id' => $alice['id'],
            'created_at' => '2026-12-12 07:00:00+00',
        ]);
        $histLikeModel = CanLike::query()->where('can_id', $histCan['id'])->where('user_id', $alice['id'])->first();
        $this->assertNotNull($histLikeModel);
        $this->assertSame('2026-12-12T07:00:00+00:00', $histLikeModel->created_at->utc()->toIso8601String());

        // 真实 HTTP 连续两次点赞（先赞新罐，稍后再赞旧罐）：验证 LikeService 写入带微秒的 TIMESTAMPTZ
        $this->likeViaHttp($alice, $newerCan['id']);
        usleep(5_000);
        $this->likeViaHttp($alice, $olderCan['id']);

        $rawNewerTs = (string) DB::table('can_likes')->where('can_id', $newerCan['id'])->where('user_id', $alice['id'])->value('created_at');
        $rawOlderTs = (string) DB::table('can_likes')->where('can_id', $olderCan['id'])->where('user_id', $alice['id'])->value('created_at');
        $this->assertGreaterThan($rawNewerTs, $rawOlderTs, '同秒内后赞的旧罐应拥有更晚的微秒级 created_at');

        $likesPage = $this->getJsonData($alice, '/v1/me/likes');
        $this->assertSame([$olderCan['id'], $newerCan['id'], $histCan['id']], array_column(array_column($likesPage['items'], 'can'), 'id'));
        $this->assertNotSame($likesPage['items'][0]['liked_at'], $likesPage['items'][0]['can']['created_at']);
        $this->assertTrue($likesPage['items'][0]['can']['liked_by_me']);
        $this->assertSame('2026-12-12T07:00:00+00:00', $likesPage['items'][2]['liked_at']);

        // 清理后再为三条列表分别测试：同微秒跨页、插新、翻页间删/取消、全页前置不可见行
        DB::table('can_likes')->delete();
        DB::table('comments')->delete();
        DB::table('can_participants')->delete();
        DB::table('cans')->delete();
        $this->flushCanRateLimits([$alice['id'], $bob['id']], 'can');
        $this->flushCanRateLimits([$alice['id'], $bob['id']], 'comment');
        $this->flushCanRateLimits([$alice['id'], $bob['id']], 'like');

        $sameTs = '2026-12-14 08:30:00.123456+00';

        // ---- 2) /v1/me/cans：前置 3 条不可见（DELETED） + 5 条同微秒可见，跨页 + 中途插新 + 翻页间删 ----
        $deletedFrontCans = [];
        for ($i = 0; $i < 3; $i++) {
            $c = $this->createCanViaHttp($alice, ['content' => "前置删除罐 $i"]);
            DB::table('cans')->where('id', $c['id'])->update([
                'visibility' => Can::VISIBILITY_DELETED,
                'created_at' => '2026-12-14 08:35:00.000000+00',
            ]);
            $deletedFrontCans[] = $c['id'];
        }
        $sameTsCanIds = [];
        for ($i = 0; $i < 5; $i++) {
            $c = $this->createCanViaHttp($alice, ['content' => "同微秒罐 $i"]);
            DB::table('cans')->where('id', $c['id'])->update(['created_at' => $sameTs]);
            $sameTsCanIds[] = $c['id'];
        }
        rsort($sameTsCanIds, SORT_STRING);

        $p1 = $this->getJsonData($alice, '/v1/me/cans?limit=2');
        $this->assertSame(array_slice($sameTsCanIds, 0, 2), array_column($p1['items'], 'id'), '前置不可见记录不造成假空页');
        $this->assertIsString($p1['next_cursor']);
        $this->assertSame($sameTsCanIds[1], KeysetCursor::decode($p1['next_cursor'], 'me:cans:' . substr(hash('sha256', $alice['id']), 0, 16))[1]);

        // 在首屏之前插入更新的罐头，并删除第 3 条（$sameTsCanIds[2]）
        $newestCan = $this->createCanViaHttp($alice, ['content' => '翻页中新增罐']);
        DB::table('cans')->where('id', $newestCan['id'])->update(['created_at' => '2026-12-14 08:40:00.000000+00']);
        $this->deleteCanViaHttp($alice, $sameTsCanIds[2]);

        $p2 = $this->getJsonData($alice, '/v1/me/cans?limit=2&cursor=' . urlencode($p1['next_cursor']));
        $this->assertSame([$sameTsCanIds[3], $sameTsCanIds[4]], array_column($p2['items'], 'id'));
        $this->assertNull($p2['next_cursor']);
        $this->assertSame($newestCan['id'], $this->getJsonData($alice, '/v1/me/cans?limit=1')['items'][0]['id']);
        $this->assertCount(3, $deletedFrontCans);

        // ---- 3) /v1/me/comments：前置 3 条不可见父罐评论 + 5 条同微秒可见，跨页 + 插新 + 删评论 ----
        $hiddenParent = $this->createCanViaHttp($bob, ['content' => '不可见父罐']);
        $visibleParent = $this->createCanViaHttp($bob, ['content' => '可见父罐']);
        for ($i = 0; $i < 3; $i++) {
            $cm = $this->commentViaHttp($alice, $hiddenParent['id'], ['content' => "前置不可见父罐评论 $i"]);
            DB::table('comments')->where('id', $cm['id'])->update(['created_at' => '2026-12-14 09:05:00.000000+00']);
        }
        $this->setVisibility($hiddenParent['id'], Can::VISIBILITY_SHADOW_HIDDEN);

        $sameTsCommentIds = [];
        for ($i = 0; $i < 5; $i++) {
            $cm = $this->commentViaHttp($alice, $visibleParent['id'], ['content' => "同微秒评论 $i"]);
            DB::table('comments')->where('id', $cm['id'])->update(['created_at' => $sameTs]);
            $sameTsCommentIds[] = $cm['id'];
        }
        rsort($sameTsCommentIds, SORT_STRING);

        $cp1 = $this->getJsonData($alice, '/v1/me/comments?limit=2');
        $this->assertSame(array_slice($sameTsCommentIds, 0, 2), array_column(array_column($cp1['items'], 'comment'), 'id'));
        $this->assertIsString($cp1['next_cursor']);
        $this->assertSame($sameTsCommentIds[1], KeysetCursor::decode($cp1['next_cursor'], 'me:comments:' . substr(hash('sha256', $alice['id']), 0, 16))[1]);

        // 首屏前插入更新评论 + 软删第 3 条
        $newestComment = $this->commentViaHttp($alice, $visibleParent['id'], ['content' => '翻页中新增评论']);
        DB::table('comments')->where('id', $newestComment['id'])->update(['created_at' => '2026-12-14 09:10:00.000000+00']);
        DB::table('comments')->where('id', $sameTsCommentIds[2])->update(['status' => Comment::STATUS_DELETED]);

        $cp2 = $this->getJsonData($alice, '/v1/me/comments?limit=2&cursor=' . urlencode($cp1['next_cursor']));
        $this->assertSame([$sameTsCommentIds[3], $sameTsCommentIds[4]], array_column(array_column($cp2['items'], 'comment'), 'id'));
        $this->assertNull($cp2['next_cursor']);
        $this->assertSame($newestComment['id'], $this->getJsonData($alice, '/v1/me/comments?limit=1')['items'][0]['comment']['id']);

        // ---- 4) /v1/me/likes：前置 3 条不可见父罐共鸣 + 5 条同微秒可见，跨页 + 插新 + 翻页间取消 ----
        $this->flushCanRateLimits([$alice['id'], $bob['id']], 'can');
        for ($i = 0; $i < 3; $i++) {
            $hc = $this->createCanViaHttp($bob, ['content' => "前置不可见共鸣罐 $i"]);
            $this->likeViaHttp($alice, $hc['id']);
            DB::table('can_likes')->where('can_id', $hc['id'])->where('user_id', $alice['id'])->update([
                'created_at' => '2026-12-14 09:20:00.000000+00',
            ]);
            $this->setVisibility($hc['id'], Can::VISIBILITY_DELETED);
        }
        $sameTsLikeCanIds = [];
        for ($i = 0; $i < 5; $i++) {
            $vc = $this->createCanViaHttp($bob, ['content' => "同微秒共鸣罐 $i"]);
            $this->likeViaHttp($alice, $vc['id']);
            DB::table('can_likes')->where('can_id', $vc['id'])->where('user_id', $alice['id'])->update([
                'created_at' => $sameTs,
            ]);
            $sameTsLikeCanIds[] = $vc['id'];
        }
        rsort($sameTsLikeCanIds, SORT_STRING);

        $lp1 = $this->getJsonData($alice, '/v1/me/likes?limit=2');
        $this->assertSame(array_slice($sameTsLikeCanIds, 0, 2), array_column(array_column($lp1['items'], 'can'), 'id'));
        $this->assertIsString($lp1['next_cursor']);
        $this->assertSame($sameTsLikeCanIds[1], KeysetCursor::decode($lp1['next_cursor'], 'me:likes:' . substr(hash('sha256', $alice['id']), 0, 16))[1]);

        // 首屏前新增一条共鸣 + 取消第 3 条共鸣
        $newestLikedCan = $this->createCanViaHttp($bob, ['content' => '翻页中新增共鸣罐']);
        $this->likeViaHttp($alice, $newestLikedCan['id']);
        DB::table('can_likes')->where('can_id', $newestLikedCan['id'])->where('user_id', $alice['id'])->update([
            'created_at' => '2026-12-14 09:30:00.000000+00',
        ]);
        $this->unlikeViaHttp($alice, $sameTsLikeCanIds[2]);

        $lp2 = $this->getJsonData($alice, '/v1/me/likes?limit=2&cursor=' . urlencode($lp1['next_cursor']));
        $this->assertSame([$sameTsLikeCanIds[3], $sameTsLikeCanIds[4]], array_column(array_column($lp2['items'], 'can'), 'id'));
        $this->assertNull($lp2['next_cursor']);
        $this->assertSame($newestLikedCan['id'], $this->getJsonData($alice, '/v1/me/likes?limit=1')['items'][0]['can']['id']);
    }

    public function testConstantQueryCountNoNPlusOneAndReadOnlySideEffects(): void
    {
        $this->makeSea(1);
        $this->makeSea(2);

        $alice = $this->makeCanUser('me-n1-alice');
        $bob = $this->makeCanUser('me-n1-bob');
        $alicePersona = $this->personas->create($alice['id'], '常数分身甲', 'av-1', null);
        $bobPersona = $this->personas->create($bob['id'], '常数分身乙', 'av-2', null);

        // 先构造 1 条基准样本（相同身份与引用构成：PERSONA + 有 reply_to_id），再扩容到 20 条不同父罐
        $this->seedNPlusOneUnit($alice, $bob, $alicePersona['id'], $bobPersona['id'], 1);

        $cansQueries1 = $this->measureGetQueries($alice, '/v1/me/cans?limit=20');
        $commentsQueries1 = $this->measureGetQueries($alice, '/v1/me/comments?limit=20');
        $likesQueries1 = $this->measureGetQueries($alice, '/v1/me/likes?limit=20');

        for ($i = 2; $i <= 20; $i++) {
            $this->flushCanRateLimits([$alice['id'], $bob['id']], 'can');
            $this->flushCanRateLimits([$alice['id'], $bob['id']], 'comment');
            $this->flushCanRateLimits([$alice['id'], $bob['id']], 'like');
            $this->seedNPlusOneUnit($alice, $bob, $alicePersona['id'], $bobPersona['id'], $i);
        }

        $this->assertCount(20, $this->getJsonData($alice, '/v1/me/cans?limit=20')['items']);
        $this->assertCount(20, $this->getJsonData($alice, '/v1/me/comments?limit=20')['items']);
        $this->assertCount(20, $this->getJsonData($alice, '/v1/me/likes?limit=20')['items']);

        $cansQueries20 = $this->measureGetQueries($alice, '/v1/me/cans?limit=20');
        $commentsQueries20 = $this->measureGetQueries($alice, '/v1/me/comments?limit=20');
        $likesQueries20 = $this->measureGetQueries($alice, '/v1/me/likes?limit=20');

        $this->assertSame($cansQueries1, $cansQueries20, '/v1/me/cans 1 条与 20 条 SQL 次数必须恒定（无 N+1）');
        $this->assertSame($commentsQueries1, $commentsQueries20, '/v1/me/comments 1 条与 20 条不同父罐 SQL 次数必须恒定（无 N+1）');
        $this->assertSame($likesQueries1, $likesQueries20, '/v1/me/likes 1 条与 20 条不同父罐 SQL 次数必须恒定（无 N+1）');

        // 只读零副作用验证：读取三条接口前后，通知未读数、捞罐 seen / 池与罐头计数均不变
        $aliceCan = $this->createCanViaHttp($alice, ['content' => '只读验证罐']);
        $this->commentViaHttp($bob, $aliceCan['id'], ['content' => '产生未读通知']);
        $this->likeViaHttp($bob, $aliceCan['id']);

        $redis = IdentityTestApp::redis();
        $seenKey = 'user:seen:' . $alice['id'];
        $poolKey = 'sea:pool:1';
        $beforeUnread = $this->getJsonData($alice, '/v1/notifications/unread-count');
        $beforeSeen = $redis->command('smembers', [$seenKey]);
        $beforePoolCount = (int) $redis->command('zcard', [$poolKey]);
        $beforeCounts = DB::table('cans')->where('id', $aliceCan['id'])->first(['reply_count', 'like_count']);

        $this->getJsonData($alice, '/v1/me/cans?limit=20');
        $this->getJsonData($alice, '/v1/me/comments?limit=20');
        $this->getJsonData($alice, '/v1/me/likes?limit=20');

        $this->assertSame($beforeUnread, $this->getJsonData($alice, '/v1/notifications/unread-count'), '读取个人中心不得改变通知未读数');
        $this->assertSame($beforeSeen, $redis->command('smembers', [$seenKey]), '读取个人中心不得修改捞罐 seen');
        $this->assertSame($beforePoolCount, (int) $redis->command('zcard', [$poolKey]), '读取个人中心不得修改捞罐池');
        $afterCounts = DB::table('cans')->where('id', $aliceCan['id'])->first(['reply_count', 'like_count']);
        $this->assertSame((int) $beforeCounts->reply_count, (int) $afterCounts->reply_count);
        $this->assertSame((int) $beforeCounts->like_count, (int) $afterCounts->like_count);
    }

    public function testDeleteUnlikeM6NotificationLinkageAndDetailReAuth(): void
    {
        $this->makeSea(1);
        $alice = $this->makeCanUser('me-m6-alice');
        $bob = $this->makeCanUser('me-m6-bob');

        // 1) A 删除自己的罐头后，从 A 的三个列表全部消失，详情返回 404
        $aliceCan = $this->createCanViaHttp($alice, ['content' => '甲自删罐']);
        $this->commentViaHttp($alice, $aliceCan['id'], ['content' => '自评']);
        $this->likeViaHttp($alice, $aliceCan['id']);

        $this->assertCount(1, $this->getJsonData($alice, '/v1/me/cans')['items']);
        $this->assertCount(1, $this->getJsonData($alice, '/v1/me/comments')['items']);
        $this->assertCount(1, $this->getJsonData($alice, '/v1/me/likes')['items']);

        $this->deleteCanViaHttp($alice, $aliceCan['id']);
        $this->assertSame([], $this->getJsonData($alice, '/v1/me/cans')['items']);
        $this->assertSame([], $this->getJsonData($alice, '/v1/me/comments')['items']);
        $this->assertSame([], $this->getJsonData($alice, '/v1/me/likes')['items']);
        $this->assertSame(404, $this->getRaw($alice, "/v1/cans/{$aliceCan['id']}")->status());

        // 2) M6 共鸣通知去重/已读与取消后重赞置顶联动
        $bobCan1 = $this->createCanViaHttp($bob, ['content' => '乙罐一']);
        $bobCan2 = $this->createCanViaHttp($bob, ['content' => '乙罐二']);

        $this->likeViaHttp($alice, $bobCan1['id']);
        $bobNotis = $this->getJsonData($bob, '/v1/notifications')['items'];
        $this->assertCount(1, $bobNotis);
        $this->assertSame(Notification::TYPE_CAN_LIKED, $bobNotis[0]['type']);
        $this->assertFalse($bobNotis[0]['is_read']);
        $originalNotiId = $bobNotis[0]['id'];

        // B 标记该通知已读
        $markResp = $this->kernel()->request('POST', '/v1/notifications/read', [
            'token' => $bob['token'],
            'remoteIp' => '198.18.99.7',
            'json' => ['ids' => [$originalNotiId]],
        ]);
        $this->assertSame(200, $markResp->status(), $markResp->rawBody());
        $this->assertSame(0, $this->getJsonData($bob, '/v1/notifications/unread-count')['total']);

        // A 取消对乙罐一的共鸣 → 从我的共鸣消失，M6 通知保留且已读状态不变
        $this->unlikeViaHttp($alice, $bobCan1['id']);
        $this->assertSame([], $this->getJsonData($alice, '/v1/me/likes')['items']);

        // A 先共鸣乙罐二，再重新共鸣乙罐一 → 乙罐一按新共鸣时间置顶，M6 仍只有 1 条原通知且保持已读
        $this->likeViaHttp($alice, $bobCan2['id']);
        usleep(5_000);
        $this->likeViaHttp($alice, $bobCan1['id']);

        $likesOrder = array_column(array_column($this->getJsonData($alice, '/v1/me/likes')['items'], 'can'), 'id');
        $this->assertSame([$bobCan1['id'], $bobCan2['id']], $likesOrder, '取消后重新共鸣必须按新时间置顶');

        $bobNotisAfter = $this->getJsonData($bob, '/v1/notifications')['items'];
        $likeNotisForCan1 = array_values(array_filter(
            $bobNotisAfter,
            static fn (array $n): bool => $n['type'] === Notification::TYPE_CAN_LIKED && ($n['target']['can_id'] ?? null) === $bobCan1['id'],
        ));
        $this->assertCount(1, $likeNotisForCan1, 'M6 对同一用户重复点赞不生成新通知');
        $this->assertSame($originalNotiId, $likeNotisForCan1[0]['id']);
        $this->assertTrue($likeNotisForCan1[0]['is_read'], '重赞不得重置原 M6 通知的已读状态');

        // 3) 从列表取出的目标随后权限变化时，详情与取消共鸣均实时鉴权返回 404
        $this->commentViaHttp($alice, $bobCan1['id'], ['content' => '留在列表中的评论目标']);
        $targetFromComments = $this->getJsonData($alice, '/v1/me/comments')['items'][0]['can']['id'];
        $this->assertSame($bobCan1['id'], $targetFromComments);
        $this->assertSame(200, $this->getRaw($alice, "/v1/cans/$targetFromComments")->status());

        // B 暗隐藏乙罐一后，A 访问详情与取消共鸣一律 404
        $this->setVisibility($bobCan1['id'], Can::VISIBILITY_SHADOW_HIDDEN);
        $this->assertSame(404, $this->getRaw($alice, "/v1/cans/$targetFromComments")->status());
        $this->unlikeViaHttp($alice, $bobCan1['id'], 404);

        // 恢复可见后改为拉黑，同样 404
        $this->setVisibility($bobCan1['id'], Can::VISIBILITY_PUBLIC);
        $this->assertSame(200, $this->getRaw($alice, "/v1/cans/$targetFromComments")->status());
        $this->blocks->blockUsersInternal($bob['id'], $alice['id'], 'USER', '测试用户');
        $this->assertSame(404, $this->getRaw($alice, "/v1/cans/$targetFromComments")->status());
        $this->unlikeViaHttp($alice, $bobCan1['id'], 404);
    }

    /** 构造 1 组 N+1 对比样本：A 自己发 1 只分身罐 + 在 B 的新分身罐下回复 B 的评论 + 共鸣 B 的新分身罐 */
    private function seedNPlusOneUnit(array $alice, array $bob, string $alicePersonaId, string $bobPersonaId, int $seq): void
    {
        $seaId = ($seq % 2) + 1;
        $this->createCanViaHttp($alice, [
            'sea_id' => $seaId,
            'content' => "甲样本罐 #$seq",
            'identity_mode' => 'PERSONA',
            'persona_id' => $alicePersonaId,
        ]);

        $bobCan = $this->createCanViaHttp($bob, [
            'sea_id' => $seaId,
            'content' => "乙样本罐 #$seq",
            'identity_mode' => 'PERSONA',
            'persona_id' => $bobPersonaId,
        ]);
        $bobComment = $this->commentViaHttp($bob, $bobCan['id'], [
            'content' => "乙评论 #$seq",
            'identity_mode' => 'PERSONA',
            'persona_id' => $bobPersonaId,
        ]);
        $this->commentViaHttp($alice, $bobCan['id'], [
            'content' => "甲回复 #$seq",
            'identity_mode' => 'PERSONA',
            'persona_id' => $alicePersonaId,
            'reply_to_id' => $bobComment['id'],
        ]);
        $this->likeViaHttp($alice, $bobCan['id']);
    }

    /** @return array<string, array> */
    private function indexMyCommentsById(array $user): array
    {
        $map = [];
        foreach ($this->getJsonData($user, '/v1/me/comments?limit=50')['items'] as $entry) {
            $map[$entry['comment']['id']] = $entry;
        }

        return $map;
    }

    /** @throws Throwable */
    private function getRaw(array $user, string $path): HttpResponse
    {
        return $this->kernel()->request('GET', $path, [
            'token' => $user['token'],
            'remoteIp' => '198.18.99.7',
        ]);
    }

    /** @throws Throwable */
    private function getJsonData(array $user, string $path, int $expectStatus = 200): array
    {
        $response = $this->getRaw($user, $path);
        $this->assertSame($expectStatus, $response->status(), "$path: " . $response->rawBody());

        return $response->json()['data'];
    }

    /** @throws Throwable */
    private function commentViaHttp(array $user, string $canId, array $overrides = [], int $expectStatus = 201): array
    {
        return $this->postJson($user, "/v1/cans/$canId/comments", array_merge([
            'content' => '测试评论',
            'identity_mode' => 'REAL',
        ], $overrides), $expectStatus);
    }

    /** @throws Throwable */
    private function likeViaHttp(array $user, string $canId, int $expectStatus = 204): void
    {
        $response = $this->kernel()->request('POST', "/v1/cans/$canId/like", [
            'token' => $user['token'],
            'remoteIp' => '198.18.99.7',
        ]);
        $this->assertSame($expectStatus, $response->status(), $response->rawBody());
    }

    /** @throws Throwable */
    private function unlikeViaHttp(array $user, string $canId, int $expectStatus = 204): void
    {
        $response = $this->kernel()->request('DELETE', "/v1/cans/$canId/like", [
            'token' => $user['token'],
            'remoteIp' => '198.18.99.7',
        ]);
        $this->assertSame($expectStatus, $response->status(), $response->rawBody());
    }

    /** @throws Throwable */
    private function deleteCanViaHttp(array $user, string $canId, int $expectStatus = 204): void
    {
        $response = $this->kernel()->request('DELETE', "/v1/cans/$canId", [
            'token' => $user['token'],
            'remoteIp' => '198.18.99.7',
        ]);
        $this->assertSame($expectStatus, $response->status(), $response->rawBody());
    }

    /** @throws Throwable */
    private function measureGetQueries(array $user, string $path): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $this->getJsonData($user, $path);

            return count(DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }
}
