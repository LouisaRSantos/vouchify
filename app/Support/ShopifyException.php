<?php

namespace App\Support;

use RuntimeException;

/** Shopify said no (userErrors, GraphQL errors, or an HTTP failure). The message is safe to store and show staff. */
class ShopifyException extends RuntimeException {}
