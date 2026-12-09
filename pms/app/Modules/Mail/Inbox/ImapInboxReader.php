<?php

namespace App\Modules\Mail\Inbox;

use App\Modules\Mail\Models\MailAccount;
use Carbon\CarbonImmutable;
use Webklex\PHPIMAP\Client;
use Webklex\PHPIMAP\ClientManager;
use Webklex\PHPIMAP\Message;

/**
 * Lector IMAP real (webklex/php-imap, protocolo en PHP: no necesita la
 * extensión imap). Deja los mensajes como no leídos en el buzón.
 */
class ImapInboxReader implements InboxReader
{
    /** Máximo de mensajes por pasada (el resto, en la siguiente). */
    public const BATCH = 50;

    public function check(MailAccount $account): void
    {
        $client = $this->client($account);
        $client->connect();
        try {
            $client->getFolderByPath($account->imap_folder ?: 'INBOX', soft_fail: false)
                ?? throw new \RuntimeException(__('No existe la carpeta :folder en el buzón.', ['folder' => $account->imap_folder]));
        } finally {
            $client->disconnect();
        }
    }

    public function fetch(MailAccount $account, ?int $afterUid, int $days = 7): array
    {
        $client = $this->client($account);
        $client->connect();
        try {
            $folder = $client->getFolderByPath($account->imap_folder ?: 'INBOX');
            $query = $folder->query()->leaveUnread()->setFetchOrderAsc()->limit(self::BATCH);
            $query = $afterUid !== null
                ? $query->whereUid(($afterUid + 1).':*')
                : $query->whereSince(CarbonImmutable::now()->subDays($days));

            $out = [];
            foreach ($query->get() as $m) {
                /** @var Message $m */
                $uid = (int) $m->getUid();
                if ($afterUid !== null && $uid <= $afterUid) {
                    continue; // «n:*» siempre incluye el último aunque sea anterior
                }
                $from = $m->getFrom()->first();
                $date = $m->getDate()->first();
                $text = $m->hasTextBody() ? $m->getTextBody() : trim(html_entity_decode(strip_tags((string) $m->getHTMLBody())));
                $out[] = [
                    'uid' => $uid,
                    'message_id' => (string) ($m->getMessageId()->first() ?: "uid-{$uid}@".$account->imap_host),
                    'from_email' => strtolower((string) ($from->mail ?? '')),
                    'from_name' => ($from->personal ?? '') ?: null,
                    'subject' => (string) $m->getSubject()->first() ?: null,
                    'body' => $text,
                    'date' => $date ? CarbonImmutable::instance($date) : CarbonImmutable::now(),
                ];
            }

            return $out;
        } finally {
            $client->disconnect();
        }
    }

    private function client(MailAccount $account): Client
    {
        return (new ClientManager)->make([
            'host' => $account->imap_host,
            'port' => $account->imap_port,
            'encryption' => $account->imap_encryption === 'none' ? false : $account->imap_encryption,
            'validate_cert' => true,
            'username' => $account->imap_username ?: $account->email,
            'password' => $account->imap_password,
            'protocol' => 'imap',
            'timeout' => 20,
        ]);
    }
}
