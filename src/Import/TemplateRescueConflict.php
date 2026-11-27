<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Raised when a Fanatically template import has to be refused because something
 changed since its preview: a template, a listing, or the translation rules.
*/

declare(strict_types=1);

namespace Luster\Import;

/**
 * The template import saves its whole selection in one transaction. This rolls it
 * back, and its message, written for the owner, says what changed. The saved
 * preview stays, so the owner can look again and import.
 */
final class TemplateRescueConflict extends \RuntimeException implements SafeMessage
{
}
