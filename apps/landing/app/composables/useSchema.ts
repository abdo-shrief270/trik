/** Puts the page's structured data (utils/schema.ts) in its head. */
export function useSchema(nodes: () => SchemaNode[]) {
  useHead({ script: [{ key: 'schema', type: 'application/ld+json', innerHTML: computed(() => schemaText(nodes())) }] })
}
