import '@shopify/ui-extensions'

// the module of each target, so `shopify` has that target's type (as Shopify CLI writes it)
declare module './src/OrderBox.tsx' {
  const shopify: import('@shopify/ui-extensions/admin.order-details.block.render').Api
  const globalThis: { shopify: typeof shopify }
}
