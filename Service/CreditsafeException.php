<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Creditsafe\Service;

/**
 * A failure the tools hand to the model as their error. The message is always written by this add-on,
 * never copied from Creditsafe's response, which can echo the search terms back.
 */
class CreditsafeException extends \RuntimeException
{
}
