<?php

namespace App\Modules\Mail\Inbox;

use App\Modules\Mail\Models\MailAccount;

/**
 * Lee el buzón (IMAP) de una cuenta. Mensaje normalizado:
 *   ['uid' => int, 'message_id' => string, 'from_email' => string, 'from_name' => ?string,
 *    'subject' => ?string, 'body' => ?string (texto), 'date' => \DateTimeInterface]
 */
interface InboxReader
{
    /** Comprueba que se puede entrar en el buzón; lanza una excepción con el motivo si no. */
    public function check(MailAccount $account): void;

    /**
     * Mensajes con UID mayor que $afterUid; sin él, los de los últimos $days días.
     *
     * @return array<int, array<string, mixed>>
     */
    public function fetch(MailAccount $account, ?int $afterUid, int $days = 7): array;
}
