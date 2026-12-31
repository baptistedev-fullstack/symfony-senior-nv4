<?php

namespace App\Infrastructure\Jobs;

/** La banque a bien signé, mais ce qu'elle dit ne se comprend pas : quelqu'un doit regarder. */
final class UnreadableBankAnswer extends \RuntimeException
{
}
