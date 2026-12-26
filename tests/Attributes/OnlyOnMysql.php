<?php

namespace Tests\Attributes;

use Attribute;

/**
 * This test (or every test of this class) only means something on MySQL. Elsewhere TestCase skips
 * it before a database is built (ADR 0054). The MySQL CI job fails if anything is skipped.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
final class OnlyOnMysql {}
