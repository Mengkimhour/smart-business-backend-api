<?php

namespace App\Support;

/**
 * The highest numbers that the forms accept. They are far above real prices, and low enough that
 * no calculated total is larger than its column in PostgreSQL (numeric(15,2) and numeric(15,3)).
 */
final class Limits
{
    /** One price or cost in USD. */
    public const PRICE = '99999999.99';

    /** Stock and quantities outside the checkout. */
    public const QUANTITY = '9999999';

    /** Cash that a customer hands over, in USD or in riel. */
    public const CASH = '9999999999999';

    /** Filters that hold an ID. "all" means no filter. */
    public const ID_FILTER = ['nullable', 'regex:/\A(all|\d{1,18})\z/'];
}
