<?php

namespace App\Apps\CmsproSmtpmail\Console\Commands;

use App\Apps\CmsproSmtpmail\Models\SmtpmailRecord;
use App\Apps\CmsproSmtpmail\Services\MailService;
use Illuminate\Console\Command;

/**
 * 发送单条记录
 *
 * 由「本地服务」应用异步拉起执行（smtpmail:send <id>），
 * 也可在服务器上手工补发指定记录。
 */
class SendRecord extends Command
{
    protected $signature = 'smtpmail:send {id : 发送记录 ID}';

    protected $description = '发送指定 ID 的邮件记录（供本地服务异步调用）';

    public function handle(MailService $service): int
    {
        $id = (int) $this->argument('id');
        $record = SmtpmailRecord::find($id);

        if ($record === null) {
            $this->error('发送记录不存在：' . $id);

            return self::FAILURE;
        }

        $finished = [SmtpmailRecord::STATUS_SUCCESS, SmtpmailRecord::STATUS_CANCELED];
        if (in_array($record->status, $finished, true)) {
            $this->info('记录 #' . $id . ' 已处理，跳过');

            return self::SUCCESS;
        }

        $service->deliver($id);
        $record->refresh();

        if ($record->status === SmtpmailRecord::STATUS_SUCCESS) {
            $this->info('记录 #' . $id . ' 发送成功');

            return self::SUCCESS;
        }

        $this->error('记录 #' . $id . ' 发送失败：' . (string) $record->error);

        return self::FAILURE;
    }
}