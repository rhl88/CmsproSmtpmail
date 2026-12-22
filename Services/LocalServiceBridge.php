<?php

namespace App\Apps\CmsproSmtpmail\Services;

use App\Enums\AppStatus;
use App\Models\AppModel;

/**
 * 本地服务桥接
 *
 * 「异步发送」不再依赖常驻队列 worker：开启后把单封邮件交给「本地服务」应用
 * （cmspro.localservice）异步执行 `php artisan smtpmail:send <记录ID>`。
 * 本地服务未安装时相关类不存在，这里统一做安全降级，避免形成硬依赖。
 */
class LocalServiceBridge
{
    /** 本地服务应用 ID */
    public const APP_ID = 'cmspro.localservice';

    /** 本地服务 HTTP 客户端类（应用未安装时不存在） */
    private const CLIENT_CLASS = 'App\\Apps\\CmsproLocalservice\\Services\\LocalServiceClient';

    /** 本地服务设置页：生成安装脚本、启动/重启服务 */
    private const SETTINGS_URL = '/admin/cmspro/localservice/settings';

    /** 应用管理页：安装或启用本地服务应用 */
    private const APPS_URL = '/admin/apps';

    /** 状态探测超时（秒） */
    private const PROBE_TIMEOUT = 3;

    /** 单次请求内的状态缓存，避免一次发送重复探测 */
    private ?array $cachedStatus = null;

    /**
     * 探测本地服务状态
     *
     * state 取值：not_installed（未安装）/ disabled（未启用）/ offline（未启动）/ online（可用）
     *
     * @return array<string,mixed>
     */
    public function status(): array
    {
        return $this->cachedStatus ??= $this->probe();
    }

    /**
     * @return array<string,mixed>
     */
    protected function probe(): array
    {
        $status = [
            'app_id' => self::APP_ID,
            'settings_url' => self::SETTINGS_URL,
            'apps_url' => self::APPS_URL,
            'version' => '',
        ];

        if (! class_exists(self::CLIENT_CLASS)) {
            return $status + $this->state('not_installed', '未安装「本地服务」应用');
        }

        $app = AppModel::query()->where('app_id', self::APP_ID)->first();
        if ($app === null) {
            return $status + $this->state('not_installed', '未安装「本地服务」应用');
        }

        if ($app->status !== AppStatus::ENABLED) {
            return $status + $this->state('disabled', '「本地服务」应用未启用');
        }

        $status['version'] = (string) ($app->version ?? '');

        $online = false;
        try {
            $online = app(self::CLIENT_CLASS)->isOnline(self::PROBE_TIMEOUT);
        } catch (\Throwable $e) {
            report($e);
        }

        return $status + ($online
            ? $this->state('online', '本地服务在线，异步发送可用')
            : $this->state('offline', '本地服务未启动或不可访问'));
    }

    /**
     * 本地服务是否在线可用
     */
    public function isOnline(): bool
    {
        return $this->status()['state'] === 'online';
    }

    /**
     * 交给本地服务异步执行单封发送
     *
     * @param int $recordId 发送记录 ID
     * @return bool true 表示本地服务已受理；false 表示调用方应回退同步发送
     */
    public function dispatchSend(int $recordId): bool
    {
        if ($recordId <= 0 || ! $this->isOnline()) {
            return false;
        }

        $command = $this->sendCommand($recordId);
        if ($command === null) {
            return false;
        }

        try {
            $taskId = app(self::CLIENT_CLASS)->execAsync(self::APP_ID, 'system.exec', [
                'command' => $command,
                'timeout' => 120,
            ]);
        } catch (\Throwable $e) {
            report($e);

            return false;
        }

        return is_string($taskId) && $taskId !== '';
    }

    /**
     * 组装 CLI 发送命令
     *
     * 本地服务以独立进程执行命令，路径必须是绝对路径（服务进程的 PATH 不含 php）。
     * 本地服务经 cmd /C 执行，参数中的引号会被转义成字面量导致命令无法解析，
     * 因此仅支持不含空白的路径；不满足时返回 null，由调用方回退同步发送。
     */
    protected function sendCommand(int $recordId): ?string
    {
        $php = $this->phpBinary();
        $artisan = base_path('artisan');
        if ($php === null || ! is_file($artisan)) {
            return null;
        }

        if (preg_match('/\s/', $php) === 1 || preg_match('/\s/', $artisan) === 1) {
            return null;
        }

        return $php . ' ' . $artisan . ' smtpmail:send ' . $recordId . ' --no-interaction';
    }

    /**
     * PHP CLI 可执行文件路径
     *
     * Web 进程运行的是 php-cgi / php-fpm，PHP_BINARY 不是 CLI 解释器，
     * 需优先取同目录下的 php 可执行文件，再退回 PHP_BINDIR 推导。
     */
    protected function phpBinary(): ?string
    {
        $name = PHP_OS_FAMILY === 'Windows' ? 'php.exe' : 'php';

        $candidates = [];
        if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') {
            $candidates[] = PHP_BINARY;
        }
        $candidates[] = dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . $name;
        $candidates[] = rtrim(PHP_BINDIR, '\\/') . DIRECTORY_SEPARATOR . $name;

        foreach (array_unique($candidates) as $candidate) {
            if (! is_file($candidate)) {
                continue;
            }

            $lower = strtolower(basename($candidate));
            if (str_contains($lower, 'cgi') || str_contains($lower, 'fpm')) {
                continue;
            }

            return realpath($candidate) ?: $candidate;
        }

        return null;
    }

    /**
     * @return array<string,mixed>
     */
    protected function state(string $state, string $message): array
    {
        return [
            'state' => $state,
            'online' => $state === 'online',
            'message' => $message,
        ];
    }
}