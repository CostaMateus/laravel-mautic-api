# Request fakes

Use the package's request fake in Laravel tests to exercise application code without connecting to Mautic. Configure the connection name and authentication type in the test application. Credentials and an accessible Mautic URL are unnecessary.

```php
use CostaMateus\Mautic\Facades\Mautic;
use CostaMateus\Mautic\Testing\RecordedRequest;

$fake = Mautic::fake([
    'GET contacts/123' => Mautic::jsonResponse(['contact' => ['id' => 123]]),
]);

$fake->forConnection('secondary')
    ->when('POST', 'contacts/new', function (RecordedRequest $request) {
        return Mautic::jsonResponse([
            'contact' => ['id' => 456, 'firstname' => $request->data()['firstname']],
        ], 201);
    });

$contact = Mautic::contacts()->get(123);
Mautic::assertSent(fn (RecordedRequest $request) => $request->endpoint() === 'contacts/123');
Mautic::assertSentCount(1);
Mautic::restore();
```

Rules match uppercase methods and case-sensitive relative paths. Use `*` for any method or within a path pattern. The connection-specific rule wins before method and endpoint specificity are compared. Query parameters are available through `query()`, and unmatched requests are recorded before they fail. The fake starts with no fallback rule.

Calling `fake()` again replaces the rules, sequence positions and records for that manager. Previously created resources and builders check the active fake at dispatch time. To inspect a connection independently, call `recorded()` or an assertion on its `forConnection()` scope.

## Responses and retries

Use `response()` for text, binary or invalid JSON, `jsonResponse()` for encoded values and `fileResponse()` for local fixtures. Each use opens an independent response body. A callback may return any of these definitions, `failedConnection()` or `failedTimeout()`.

```php
Mautic::fake([
    'GET contacts/123' => Mautic::sequence([
        Mautic::response('', 503, ['Retry-After' => '1']),
        Mautic::jsonResponse(['contact' => ['id' => 123]]),
    ]),
]);

$result = Mautic::http()->retry(2)->get('contacts/123');
Mautic::assertSentCount(2);
Mautic::assertSequencesAreEmpty();
```

Retries consume one entry per attempt and use the advanced client's existing policy with simulated waiting. Attempts share an operation ID and have consecutive attempt numbers. An exhausted sequence fails without consulting any lower-priority rule.

## Transfers

```php
Mautic::fake([
    'POST files/new' => Mautic::jsonResponse(['ok' => true]),
    'GET themes/blank' => Mautic::fileResponse(
        __DIR__.'/fixtures/theme.zip',
        200,
        ['Content-Type' => 'application/zip'],
    ),
]);

Mautic::http()->attachFile('file', __DIR__.'/fixtures/upload.txt')->post('files/new');
$download = Mautic::http()->validateZip()->download('themes/blank', $destination);
```

Multipart limits and stream ownership are enforced. Records retain attachment metadata. Downloads write to disk with the same temporary-file and publication rules as real downloads. ZIP validation still requires the optional `ext-zip` extension. Neither transfer retries automatically.

The fake covers requests managed by the package. It blocks the package's OAuth administration while active. Independent HTTP clients and factories remain outside that scope. Simulated transfers verify application behavior, local file handling and package limits. Physical network interruption, actual Mautic behavior and custom transport interoperability require integration tests. Use synthetic request data in test fixtures.
