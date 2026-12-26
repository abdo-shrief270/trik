<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\Shopify;

/** The GraphQL documents of Shopify's order editing and manual payments (#111, #116, #191); write_order_edits, write_orders. */
final class ShopifyOrderEdits
{
    private const string MONEY = '{ shopMoney { amount } }';

    private const string CALCULATED = 'id totalPriceSet '.self::MONEY.' taxLines { priceSet '.self::MONEY.' }';

    private const string ERRORS = 'userErrors { field message }';

    /** Nothing changes until the commit: a session that is never committed is dropped by Shopify. */
    public const string BEGIN = 'mutation ($id: ID!) { orderEditBegin(id: $id) { calculatedOrder { '.self::CALCULATED
        .' shippingLines { id title price '.self::MONEY.' } lineItems(first: 100) { pageInfo { hasNextPage } nodes { id title variantTitle sku quantity discountedUnitPriceSet '.self::MONEY.' } }'
        .' originalOrder { cancelledAt merchantEditable merchantEditableErrors taxesIncluded currencyCode presentmentCurrencyCode updatedAt } } '.self::ERRORS.' } }';

    public const string SET_QUANTITY = 'mutation ($id: ID!, $line: ID!, $quantity: Int!) { orderEditSetQuantity(id: $id, lineItemId: $line, quantity: $quantity, restock: true) { calculatedOrder { '.self::CALCULATED.' } '.self::ERRORS.' } }';

    public const string ADD_VARIANT = 'mutation ($id: ID!, $variant: ID!, $quantity: Int!) { orderEditAddVariant(id: $id, variantId: $variant, quantity: $quantity, allowDuplicates: true) { calculatedLineItem { id discountedUnitPriceSet '.self::MONEY.' } calculatedOrder { '.self::CALCULATED.' } '.self::ERRORS.' } }';

    public const string ADD_CUSTOM = 'mutation ($id: ID!, $title: String!, $price: MoneyInput!, $quantity: Int!) { orderEditAddCustomItem(id: $id, title: $title, price: $price, quantity: $quantity, requiresShipping: true, taxable: false) { calculatedLineItem { id discountedUnitPriceSet '.self::MONEY.' } calculatedOrder { '.self::CALCULATED.' } '.self::ERRORS.' } }';

    public const string ADD_DISCOUNT = 'mutation ($id: ID!, $line: ID!, $discount: OrderEditAppliedDiscountInput!) { orderEditAddLineItemDiscount(id: $id, lineItemId: $line, discount: $discount) { calculatedOrder { '.self::CALCULATED.' } '.self::ERRORS.' } }';

    public const string REMOVE_SHIPPING = 'mutation ($id: ID!, $line: ID!) { orderEditRemoveShippingLine(id: $id, shippingLineId: $line) { calculatedOrder { '.self::CALCULATED.' } '.self::ERRORS.' } }';

    public const string ADD_SHIPPING = 'mutation ($id: ID!, $shipping: OrderEditAddShippingLineInput!) { orderEditAddShippingLine(id: $id, shippingLine: $shipping) { calculatedOrder { '.self::CALCULATED.' } '.self::ERRORS.' } }';

    public const string COMMIT = 'mutation ($id: ID!, $note: String) { orderEditCommit(id: $id, notifyCustomer: false, staffNote: $note) { order { id updatedAt } '.self::ERRORS.' } }';

    public const string VARIANTS_BY_SKU = 'query ($query: String!) { productVariants(first: 20, query: $query) { nodes { id title sku product { title } } } }';

    public const string PRODUCTS_BY_TITLE = 'query ($query: String!) { products(first: 5, query: $query) { nodes { title variants(first: 100) { nodes { id title sku } } } } }';

    private const string PAID = 'note displayFinancialStatus totalReceivedSet '.self::MONEY.' totalOutstandingSet '.self::MONEY;

    public const string PAYMENT_STATE = 'query ($id: ID!) { shop { plan { shopifyPlus } } order(id: $id) { cancelledAt currencyCode presentmentCurrencyCode '.self::PAID.' } }';

    /** Without `amount` it records everything still owed, on every plan. */
    public const string PAY_REST = 'mutation ($id: ID!) { orderCreateManualPayment(id: $id) { order { '.self::PAID.' } '.self::ERRORS.' } }';

    /** A part of it: Shopify takes `amount` on Shopify Plus stores only. */
    public const string PAY_PART = 'mutation ($id: ID!, $amount: MoneyInput!) { orderCreateManualPayment(id: $id, amount: $amount) { order { '.self::PAID.' } '.self::ERRORS.' } }';
}
