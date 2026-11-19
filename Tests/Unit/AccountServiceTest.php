<?php

namespace App\Apps\CmsproSmtpmail\Tests\Unit;

use App\Apps\CmsproSmtpmail\Exceptions\SmtpmailException;
use App\Apps\CmsproSmtpmail\Services\AccountService;
use App\Apps\CmsproSmtpmail\Tests\SmtpmailTestCase;

/**
 * 发信账号服务单元测试
 */
class AccountServiceTest extends SmtpmailTestCase
{
    public function test_密码加密存储且可解密(): void
    {
        $service = app(AccountService::class);
        $account = $service->create([
            'name' => '主账号',
            'code' => 'primary',
            'host' => 'smtp.example.com',
            'from_address' => 'primary@example.com',
            'username' => 'primary@example.com',
            'password' => 'my-secret',
        ]);

        $this->assertNotSame('my-secret', $account->password);
        $this->assertSame('my-secret', $service->decryptPassword($account));
        $this->assertArrayNotHasKey('password', $account->toSummaryArray());
        $this->assertTrue($account->toSummaryArray()['has_password']);
    }

    public function test_更新时密码留空保持原密文(): void
    {
        $service = app(AccountService::class);
        $account = $service->create([
            'name' => '主账号', 'code' => 'primary', 'host' => 'smtp.example.com',
            'from_address' => 'primary@example.com', 'password' => 'my-secret',
        ]);
        $original = $account->password;

        $updated = $service->update((int) $account->id, ['name' => '改名', 'password' => '']);

        $this->assertSame('改名', $updated->name);
        $this->assertSame($original, $updated->password);
        $this->assertSame('my-secret', $service->decryptPassword($updated));
    }

    public function test_可选字段传null时按空串写入(): void
    {
        // 表单未填写的字段经框架 ConvertEmptyStringsToNull 后为 null，非空列不能写入 null
        $account = app(AccountService::class)->create([
            'name' => '主账号', 'code' => 'primary', 'host' => 'smtp.example.com',
            'from_address' => 'primary@example.com',
            'username' => null, 'from_name' => null, 'reply_to' => null,
        ]);

        $this->assertSame('', $account->username);
        $this->assertSame('', $account->from_name);
        $this->assertSame('', $account->reply_to);
    }

    public function test_首个账号自动设为默认(): void
    {
        $account = app(AccountService::class)->create([
            'name' => '主账号', 'code' => 'primary', 'host' => 'smtp.example.com',
            'from_address' => 'primary@example.com',
        ]);

        $this->assertSame(1, (int) $account->is_default);
        $this->assertSame('primary', app(AccountService::class)->defaultAccount()?->code);
    }

    public function test_编码格式非法时抛出业务异常(): void
    {
        $this->expectException(SmtpmailException::class);
        $this->expectExceptionMessage('账号编码仅允许小写字母');

        app(AccountService::class)->create([
            'name' => '非法', 'code' => 'Upper-Case', 'host' => 'smtp.example.com',
            'from_address' => 'a@example.com',
        ]);
    }

    public function test_编码重复时抛出业务异常(): void
    {
        $service = app(AccountService::class);
        $service->create([
            'name' => 'A', 'code' => 'same', 'host' => 'smtp.example.com',
            'from_address' => 'a@example.com',
        ]);

        $this->expectException(SmtpmailException::class);
        $service->create([
            'name' => 'B', 'code' => 'same', 'host' => 'smtp.example.com',
            'from_address' => 'b@example.com',
        ]);
    }

    public function test_设为默认后其他账号取消默认(): void
    {
        $service = app(AccountService::class);
        $first = $service->create([
            'name' => 'A', 'code' => 'aaa', 'host' => 'smtp.example.com', 'from_address' => 'a@example.com',
        ]);
        $second = $service->create([
            'name' => 'B', 'code' => 'bbb', 'host' => 'smtp.example.com', 'from_address' => 'b@example.com',
        ]);

        $service->setDefault((int) $second->id);

        $this->assertSame(0, (int) $first->fresh()->is_default);
        $this->assertSame(1, (int) $second->fresh()->is_default);
    }

    public function test_默认账号缓存的是标量id而非模型对象(): void
    {
        $service = app(AccountService::class);
        $service->create([
            'name' => '主账号', 'code' => 'primary', 'host' => 'smtp.example.com',
            'from_address' => 'primary@example.com',
        ]);

        // 首次调用填充缓存
        $this->assertNotNull($service->defaultAccount());

        $cached = \Illuminate\Support\Facades\Cache::get('smtpmail:takeover:account_id');
        $this->assertNotNull($cached, '应写入 id 缓存键');
        $this->assertIsInt($cached, '新缓存值必须是标量 id，不得是模型对象');
        $this->assertGreaterThan(0, $cached);
    }

    public function test_旧键残留损坏对象时默认账号仍可正常工作(): void
    {
        // 模拟 Redis 场景下旧版缓存的模型对象反序列化为残缺对象
        \Illuminate\Support\Facades\Cache::put(
            'smtpmail:takeover:account',
            new \stdClass(),
            300
        );

        $service = app(AccountService::class);
        $service->create([
            'name' => '主账号', 'code' => 'primary', 'host' => 'smtp.example.com',
            'from_address' => 'primary@example.com',
        ]);

        $this->assertSame('primary', $service->defaultAccount()?->code);
    }

    public function test_默认账号被禁用后缓存命中也不返回(): void
    {
        $service = app(AccountService::class);
        $account = $service->create([
            'name' => '主账号', 'code' => 'primary', 'host' => 'smtp.example.com',
            'from_address' => 'primary@example.com',
        ]);

        // 填充缓存（此时缓存中只有 id）
        $this->assertNotNull($service->defaultAccount());

        // 绕过 service 直接禁用，模拟账号状态在库中被改动而缓存未及时清理
        \App\Apps\CmsproSmtpmail\Models\SmtpmailAccount::whereKey($account->id)->update(['status' => 0]);

        $this->assertNull($service->defaultAccount(), '账号禁用后即使缓存命中也不应返回该账号');
    }
}
