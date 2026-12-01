<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 The Join Rules "Available Tokens" card, shared by the Global Rules Template page
 and the per-listing rules editor (which Edit Listing's Forms tab also includes).
 Each row is clickable: it puts its token in the rules textarea at the cursor, the
 same way the Collective Templates page's token rows do (admin.js section 42). The
 paired {if_gate_checkbox} row wraps whatever is selected.

 Expects $rules_tokens_textarea: the id of the textarea the rows fill in.
*/

declare(strict_types=1);

use Luster\Core\View;

$_rulesTok = static fn(string $token, string $label, string $desc): string =>
    '<tr class="tok-row" tabindex="0" role="button"'
    . ' title="'          . View::e($desc)  . '"'
    . ' aria-label="Insert ' . View::e($label) . '. ' . View::e($desc) . '"'
    . ' data-textarea="'  . View::e($rules_tokens_textarea) . '"'
    . ' data-token="'     . View::e($token) . '">'
    . '<td class="token-cell" data-desc="' . View::e($desc) . '"><code>' . View::e($label) . '</code></td>'
    . '</tr>' . "\n";
?>
      <details class="card chevron">
        <summary class="chevron-head">Available Tokens</summary>
        <div class="chevron-body">
          <p class="form-hint mb-md">Use these in your rules template &mdash; they're replaced when shown to fans. Click a token to add it where your cursor is.</p>
          <table class="et-token-table et-token-table--compact"><tbody>
            <?= $_rulesTok('{subject}',       '{subject}',       'Listing subject name') ?>
            <?= $_rulesTok('{listing_title}', '{listing_title}', 'Listing title') ?>
            <?= $_rulesTok('{listing_url}',   '{listing_url}',   "Listing's external URL") ?>
            <?= $_rulesTok('{join_url}',      '{join_url}',      'Link to the join form') ?>
            <?= $_rulesTok('{update_url}',    '{update_url}',    'Link to the update form') ?>
            <?= $_rulesTok('{gate_checkbox}', '{gate_checkbox}', 'Agreement checkbox (empty in button mode)') ?>
            <?= $_rulesTok('{gate_button}',   '{gate_button}',   'Agreement button (label from Gate Label)') ?>
            <?= $_rulesTok('{if_gate_checkbox}{/if_gate_checkbox}', '{if_gate_checkbox}...{/if_gate_checkbox}', 'Wraps content shown only when the gate style is "Checkbox + Button" (removed entirely in "Single Button" mode)') ?>
          </tbody></table>
        </div>
      </details>
<?php unset($_rulesTok); ?>
