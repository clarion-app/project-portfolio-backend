<?php

namespace ClarionApp\ProjectPortfolio\Scan;

/**
 * The check_seconds deadline passed (checked between the steps; a hung
 * call the operating system blocks is not interrupted — its claim lapses
 * after claim_seconds).
 */
final class CheckTimeout extends \RuntimeException
{
}
