<?php

namespace App\Security;

use RuntimeException;

/** A message that cannot be authenticated. Which check failed is not revealed. */
final class EnvelopeInvalid extends RuntimeException {}
