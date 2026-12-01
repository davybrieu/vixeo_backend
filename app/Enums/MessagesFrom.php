<?php

namespace App\Enums;

/**
 * Who may write to a member (« Paramètres » → « Messages » of the apps, developer's request,
 * 01/12/2026): start a conversation with it, add it to a group, or keep writing in a request it has
 * not accepted yet. Conversations it already accepted are not concerned.
 */
enum MessagesFrom: string
{
    /** Every member (the default). */
    case Everyone = 'everyone';

    /** Only the accounts it follows (follow accepted). */
    case Following = 'following';

    /** Nobody. */
    case Nobody = 'nobody';
}
