# API: standardized responses and business error handling

This document describes the standardized JSON response structure and the
business-error strategy based on assertion objects.

## Response bodies

Routes rendering a model answer through [response selection](response-selection.md):
`GET` returns the resource; `POST`, `PUT` and `PATCH` return `204 No Content`
unless the client sends `?response=resource`; `DELETE` always returns `204`.
The client chooses the fields and nested resources with `fields` and `include`.

Routes that render no model build their JSON in the controller and always
answer a body: the IAM sign-in payload and its messages, the import and export
datasets, the mapping suggestion and column words of an import, and the inventory lots and stock summary. File downloads stream the file itself.

## 1. JSON response structure

### Success

- A success with data answers `data`, plus `meta` on lists (cursor
  pagination). It carries no `message`.
- An action with nothing to show answers `204 No Content`, or only `message`
  when the client must display a confirmation (sign-in code sent, logged out,
  organization created).

```json
{ "data": { "id": "…", "name": "…" } }
```

### Errors

Every error answers `message` (translated, for people) and `code` (stable,
for programs). Only two kinds add more:

| Key | When | Content |
| --- | --- | --- |
| `message` | every error | translated text |
| `code` | every error | stable identifier; clients switch on it |
| `errors` | validation only | field name → messages |
| `context` | business refusals only | data the client can act on |

Validation (422):

```json
{
  "message": "The given data was invalid.",
  "code": "validation_failed",
  "errors": { "email": ["The email field is required."] }
}
```

Business refusal (422 by default, see section 2):

```json
{
  "message": "Customer Acme is inactive.",
  "code": "sale.customer_inactive",
  "context": { "customer_id": "…" }
}
```

Framework errors answer only `message` and `code`:

| Status | `code` |
| --- | --- |
| 401 | `unauthenticated` |
| 403 | `forbidden` |
| 404 | `not_found` |
| 405 | `method_not_allowed` |
| 429 | `too_many_requests` |
| 500 and other server errors | `server_error` |

`code` sits at the root, not under `errors`: a validated field may itself be
named `code`.

## 2. Business errors with assertions

The [business exception rules](../architecture/coding-rules/exceptions.md)
describe how exceptions are organized. Rules for one model are grouped in a
model exception and exposed through named static methods.

Basic validation, such as types and required fields, belongs to Form Requests.
Validated values are transported to services through Data classes. More
complex business logic uses dedicated assertion objects.

### The problem

Business logic, such as preventing a user from applying to a job when an
active application already exists, can quickly overload services or
controllers.

### The solution: assertions and `AssertionException`

Assertion objects encapsulate one business rule. When the condition is not
met, the assertion object throws an `AssertionException`.

`Lahatre\Shared\Exceptions\AssertionException` is the abstract base class for
all business assertion exceptions.

**Example of a specific `AssertionException`:**

```php
namespace Lahatre\Catalog\Exceptions;

use Lahatre\Shared\Exceptions\AssertionException;

class ProductOutOfStockException extends AssertionException
{
    public function __construct(string $productId)
    {
        parent::__construct(
            'Product is out of stock.',
            ['product_id' => $productId]
        );
    }
}
```

### Codes and context

- The code of a business refusal is `<exception>.<factory>` in snake_case,
  without the `Exception` suffix: `SaleException::customerInactive()` answers
  `sale.customer_inactive`, `PlanVersionException::notPublished()` answers
  `plan_version.not_published`. `AssertionException` derives it from the
  static factory that built it; a factory may set its own code instead.
- Codes are part of the API contract. An architecture test lists every code
  and checks they are unique, so renaming a factory fails a test before it
  breaks a client.
- `context` is answered in every environment. It holds only what the caller
  is allowed to see: identifiers and values of their own organization, never
  a class name, another organization's identifier, SQL, a file path or a
  stack trace. Technical details go to the logs. An empty context is `{}`.

### Centralized error handling

`bootstrap/app.php` renders every `AssertionException` the same way:
`message`, `code` and `context`, with status 422. An exception class declares
another status by overriding `status()`, only when the client must treat the
whole family differently. Billing's `FeatureUnavailableException` and
`SubscriptionRequiredException` answer 403, because the client offers a plan
from their context:

```json
{
  "message": "The current plan allows at most 10; this limit is reached.",
  "code": "feature_unavailable.limit_reached",
  "context": {
    "feature_key": "catalog.stock_locations",
    "allowance": 10,
    "current_quantity": 10
  }
}
```

A refused request outside an assertion follows the same shape. An incomplete
profile answers 403:

```json
{
  "message": "Complete your first and last name before continuing.",
  "code": "profile_incomplete",
  "context": { "missing": ["first_name", "last_name"] }
}
```
