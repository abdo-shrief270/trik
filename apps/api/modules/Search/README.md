# Search

The command bar (M5): one search over customers, orders and conversations in the active workspace.

**No tables.** **Flag:** `command_bar` (`none` in production).

## HTTP API

`GET /v1/search?q=&limit=` (2 to 100 characters; `limit` 1–10, default 5). Any member: each section follows the
person's own permissions and its feature, and is `null` when they may not see it (`contacts.contacts.view` + `contacts`,
`orders.orders.view` + `orders`, `inbox.conversations.view` + `inbox`). `SEARCH_PER_MINUTE` (90) searches a person a
minute per workspace, counted after the workspace check (429 `too-many-searches`).

## How it works (`Application\CommandSearch`)

Every lookup is indexed and bounded, through the other modules' Application classes only:

- customers: `Contacts\Application\ContactDirectory::search` (the trigram name search through its definer function;
  a phone prefix only for people with `contacts.pii.view`, #85) and `find`;
- conversations: the customers' own (`Inbox\Application\ConversationReader::forContacts`);
- orders: `Orders\Application\OrderSearch` (the number as typed or with `#`, on `orders_orders_number_idx`; the phone
  prefix for people who see phones, on `orders_orders_phone_idx`; the customers found, on `orders_orders_contact_idx`).

Phones are masked without `contacts.pii.view`.
