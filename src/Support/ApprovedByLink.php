<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 The {approved_by_link} stats token: the network a listing is approved by, as a
 link with the network's full name.
*/

declare(strict_types=1);

namespace Luster\Support;

/**
 * Builds {approved_by_link} from the listing's "Approved By" setting and its saved
 * Approval Page URL. Shared by the public stats embed and the admin Preview, so
 * the two can't drift apart.
 *
 * The link goes where {tfl_url} / {tafl_url} go: the approval page when one is
 * saved, otherwise the network's home page. The text is the network's full name,
 * the same wording {network_name} uses. A listing that isn't approved by a
 * network gets an empty string, so wrap it in {if_approved_by} to hide the words
 * around it.
 */
final class ApprovedByLink
{
    private const NETWORKS = [
        'tfl'  => ['name' => 'The Fanlistings Network',       'home' => 'https://thefanlistings.org/'],
        'tafl' => ['name' => 'The Anime Fanlistings Network', 'home' => 'https://www.animefanlistings.com/'],
    ];

    /** The link as HTML, escaped, or '' when the listing isn't approved by a network. */
    public static function html(string $approvedBy, string $approvalUrl): string
    {
        $network = self::NETWORKS[$approvedBy] ?? null;
        if ($network === null) {
            return '';
        }
        $url = $approvalUrl !== '' ? $approvalUrl : $network['home'];

        return '<a href="' . htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">'
            . htmlspecialchars($network['name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</a>';
    }
}
