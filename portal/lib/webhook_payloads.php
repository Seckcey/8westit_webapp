<?php
/**
 * Milepost — pure webhook payload builders (no bootstrap, no network, no config).
 *
 * Split out of lib/webhook.php so the hermetic suite can prove payload shapes without a database.
 * The sender (webhook_send) stays in lib/webhook.php; these functions only BUILD the bytes.
 */
declare(strict_types=1);

/**
 * Microsoft Teams incoming-webhook payload (the Workflows/Power Automate mechanism — the O365
 * connector era's plain {"text"} form is retired). One Adaptive Card: bold subject line + body as
 * a wrapped, monospace-free text block. All content flows through json_encode, so alert text can
 * never inject card structure.
 */
function mp_teams_webhook_payload(string $subject, string $body): string
{
    $card = [
        'type'    => 'message',
        'attachments' => [[
            'contentType' => 'application/vnd.microsoft.card.adaptive',
            'content' => [
                '$schema' => 'http://adaptivecards.io/schemas/adaptive-card.json',
                'type'    => 'AdaptiveCard',
                'version' => '1.4',
                'body'    => [
                    ['type' => 'TextBlock', 'text' => $subject, 'weight' => 'Bolder', 'wrap' => true],
                    ['type' => 'TextBlock', 'text' => $body, 'wrap' => true],
                ],
            ],
        ]],
    ];
    return json_encode($card, JSON_UNESCAPED_SLASHES);
}
