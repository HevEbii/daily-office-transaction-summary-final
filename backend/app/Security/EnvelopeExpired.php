<?php

namespace App\Security;

use RuntimeException;

/** An authentic message whose expiry time has passed. */
final class EnvelopeExpired extends RuntimeException {}
