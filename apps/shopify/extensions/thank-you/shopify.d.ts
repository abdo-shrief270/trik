import '@shopify/ui-extensions'

// the module of each target, so `shopify` has that target's type (as Shopify CLI writes it)
declare module './src/ThankYou.tsx' {
  const shopify: import('@shopify/ui-extensions/purchase.thank-you.block.render').Api
  const globalThis: { shopify: typeof shopify }
}
