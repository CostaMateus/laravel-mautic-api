# Typed Contacts and Emails

Use the typed resources for HTTP status, normalized payloads, and classified
exceptions. The generic `Mautic::request()` and `requestOn()` methods preserve
their existing returns and exception behavior.

```php
use CostaMateus\Mautic\Facades\Mautic;

$connection = Mautic::on('service');
$contacts = $connection->contacts();
$emails = $connection->emails();

$contact = $contacts->get(123);
$page = $contacts->getList(search: 'Alex', start: 0, limit: 25, orderByDir: 'asc');
$next = $page->nextStart();
$ids = $page->collect()->pluck('id');
$email = $emails->get(456);
```

Calling `Mautic::contacts()` or `Mautic::emails()` selects the default connection.
A named connection leaves the default alone. Resources use the same configured
Basic Authentication, Authorization Code, or Client Credentials as generic
requests. Authorization Code connections require a completed authorization
before a typed operation can succeed.

| Operations | Contacts | Emails |
| --- | --- | --- |
| Read one | `get($id)` | `get($id)` |
| List | `getList(...)` | `getList(...)` |
| Create | `create($data)` | `create($data)` |
| Partial update | `update($id, $data)` | `update($id, $data)` |
| Replace | `replace($id, $data)` | `replace($id, $data)` |
| Delete | `delete($id)` | `delete($id)` |
| Send to one contact | — | `sendToContact($emailId, $contactId, $tokens)` |

`update()` uses PATCH. `replace()` uses PUT and can remove or reset omitted
fields. Mautic can create a record on PUT, depending on its API and permissions.
Provide a complete payload when replacing records. For email replacement on the
tested Mautic snapshot, include a valid `language` field.
`getList()` accepts `search`, `start`, `limit`, `orderBy`, `orderByDir`,
`publishedOnly`, and `minimal`. The latter controls the server's serialization
groups. Use `nextStart()` to paginate manually. Empty pages return no next offset.

```php
$contact = $contacts->create(['firstname' => 'Alex', 'email' => 'alex@example.test']);
$id = $contact->data('id');
$contacts->update($id, ['lastname' => 'Example']);
$contacts->replace($id, ['firstname' => 'Alex', 'email' => 'alex@example.test']);
$contacts->delete($id);
```

`MauticResponseInterface` exposes the original decoded body through `raw()`,
alongside HTTP status, the connection name, resource, and operation. Single
responses support dot notation through `data()` and `has()`, preserving a
present null. Collections expose `items()`, `total()`, iteration, `count()`,
and `collect()`. Standard array and JSON conversion returns normalized data.
`raw()` includes Mautic's envelope and may contain contact or email data.
Avoid logging it indiscriminately.

```php
use CostaMateus\Mautic\Exceptions\EmailSendException;

try {
    $result = $emails->sendToContact(456, 123, ['{customer}' => 'Alex']);
} catch (EmailSendException $error) {
    // Mautic reported a functional sending failure.
}
```

Custom field aliases can be included in contact write payloads. The client does not change Do Not Contact settings. Mautic applies the email
template's configured policy. A confirmed send means Mautic accepted the
operation. Delivery is not guaranteed. The client does not automatically replay
sends after a timeout, connection failure, or HTTP 401.

Typed operations throw specialized subclasses of `MauticException`.
`ConfigurationException` and `AuthenticationException` cover local
configuration and authentication failures. `TransportException` and
`TimeoutException` cover communication failures. `InvalidResponseException`
covers missing or malformed payloads. `ApiException` covers HTTP and functional
failures, including authorization, missing resources, validation, rate limits,
server failures, and rejected sends. `RateLimitException::getRetryAfter()` is
expressed in seconds when available. Exceptions retain safe context without
attaching the request, raw response, or upstream exception.

### Custom factory overrides

Overrides of `MauticFactory::callConnection()` may continue returning the
existing legacy result for `request()` and `requestOn()`. For typed operations,
delegate to `parent::callConnection()` and return its result unchanged. If
the override performs its own HTTP request, return the actual PSR-7
`ResponseInterface` on the typed path, identified by
`$config['_mautic_response'] === \Psr\Http\Message\ResponseInterface::class`.
Preserve the connection's transport policy and do not replay mutating
requests. Legacy arrays and status integers do not carry the HTTP metadata
needed by typed resources and produce `InvalidResponseException` there.

Connection and resource handles are runtime objects. Their debug output
shows the connection name, and PHP serialization is disabled for those handles.
