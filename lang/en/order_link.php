<?php

/*
 * «Copy order link» in Admin > Orders > order (resources/views/admin/orders/_link.blade.php).
 */

return [
    'title' => 'Order link for the customer',
    'copy' => 'Copy order link',
    'copy_aria' => 'Copy the link of order :number',
    'help' => 'The same link as in the confirmation email: send it to the customer by WhatsApp if the email did not reach them. It does not expire: whoever has it sees the order and can pay it, so send it only to the customer.',
    'copying' => 'Copying…',
    'copied' => 'Copied. You can paste the link in WhatsApp now.',
    'manual' => 'It could not be copied automatically: the link is selected below, copy it with Ctrl+C (or long-press on a phone).',
    'field' => 'Order link',
    'failed' => 'The link could not be loaded. Reload the page and try again.',
    'unavailable' => 'This order has no link to copy: it was saved under another key of the site (for example, a copy restored from another server). The link the customer got by email still works.',
];
