<?php

declare(strict_types=1);

namespace Burrow\Services;

use RuntimeException;

/**
 * A theme template has a mistake in it. The message is written for the
 * theme's author, e.g. "Line 12: Unexpected end of template."
 */
final class ThemeRenderException extends RuntimeException
{
}
