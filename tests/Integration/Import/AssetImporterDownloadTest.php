<?php

declare(strict_types=1);

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use UAMSWeb\Aether\Bynder\Import\AssetImporter;
use UAMSWeb\Aether\Bynder\Import\HostResolver;
use UAMSWeb\Aether\Bynder\Import\ImportFailed;
use UAMSWeb\Aether\Bynder\Tests\Fixtures\FixedHostResolver;

require_once __DIR__.'/AssetImporterHelpers.php';

/**
 * The importer downloads only from hosts that resolve to public addresses,
 * connecting to the address it checked, and checks each redirect the same
 * way (UAMS-Web/aether-bynder#36). Split from `AssetImporterTest.php` so
 * neither class bounds a parallel run. Every request is faked, and each test
 * has its own container directory, disk and temporary directory.
 *
 * @command  vendor/bin/pest tests/Integration/Import/AssetImporterDownloadTest.php
 */
beforeEach(function (): void {
    bimSetUp();
});

afterEach(function (): void {
    bimTearDown();
});

it('downloads from a host that resolves only to public addresses, connecting to the address it checked', function (): void {
    // Resolve the file's host to two public addresses, and record the cURL options its request is sent with
    $resolver = new FixedHostResolver(['files.example.test' => ['151.101.1.1', '151.101.65.1']]);
    app()->instance(HostResolver::class, $resolver);
    $pins = [];
    bimFakeBynder(download: 'https://files.example.test/o/campus.pdf', file: static function (Request $request, array $options) use (&$pins) {
        $pins[] = bimPin($options);

        return Http::response(bimImage());
    });

    // Import
    $result = bimImporter()->import('A1B2C3D4-0000-4000-8000-000000000001');

    // Expect the file saved, its host looked up once, and the request pinned to the first address on the URL's port
    expect($result->asset->path())->toBe('bynder/campus-aerial.pdf')
        ->and($resolver->asked)->toBe(['files.example.test'])
        ->and($pins)->toBe([['files.example.test:443:151.101.1.1']]);
});

it('pins a plain HTTP download, and one on its own port, to that port', function (string $download, string $pin): void {
    // Record the cURL options the file's request is sent with
    $pins = [];
    bimFakeBynder(download: $download, file: static function (Request $request, array $options) use (&$pins) {
        $pins[] = bimPin($options);

        return Http::response(bimImage());
    });

    // Import
    bimImporter()->import('A1B2C3D4-0000-4000-8000-000000000001');

    // Expect the pin on the port the URL reaches
    expect($pins)->toBe([[$pin]]);
})->with([
    'plain HTTP' => ['http://files.example.test/o/campus.pdf', 'files.example.test:80:151.101.1.1'],
    'its own port' => ['https://files.example.test:8443/o/campus.pdf', 'files.example.test:8443:151.101.1.1'],
]);

it('refuses a host that resolves to an address that is not public, and downloads and saves nothing', function (string ...$addresses): void {
    // Resolve the file's host to the addresses
    app()->instance(HostResolver::class, new FixedHostResolver(['files.example.test' => $addresses]));
    bimFakeBynder();

    // Expect the refusal naming the host, no request for the file, and nothing left anywhere
    $thrown = bimThrown();
    expect($thrown)->toBeInstanceOf(ImportFailed::class)
        ->and($thrown?->getMessage())->toBe('The file of the Bynder asset A1B2C3D4-0000-4000-8000-000000000001 is served from files.example.test, which is not a public address, so it was not downloaded. Nothing was saved.')
        ->and(bimRequests('files.example.test'))->toHaveCount(0)
        ->and(bimFiles())->toBe([])
        ->and(bimTemporaryFiles())->toBe([]);
})->with([
    'loopback' => ['127.0.0.1'],
    'private' => ['10.1.2.3'],
    'link-local, the cloud metadata address' => ['169.254.169.254'],
    'shared address space' => ['100.64.0.1'],
    'unspecified' => ['0.0.0.0'],
    'IPv6 loopback' => ['::1'],
    'IPv6 unique local' => ['fd00::1'],
    'a public address beside a private one' => ['151.101.1.1', '192.168.1.10'],
]);

it('refuses an IP address in the URL that is not public, without looking it up', function (string $download, string $host): void {
    // Record lookups, and give the address as the download location
    $resolver = new FixedHostResolver;
    app()->instance(HostResolver::class, $resolver);
    bimFakeBynder(download: $download);

    // Expect the refusal naming the address, no lookup, and no request for the file
    expect(bimThrown()?->getMessage())->toBe("The file of the Bynder asset A1B2C3D4-0000-4000-8000-000000000001 is served from {$host}, which is not a public address, so it was not downloaded. Nothing was saved.")
        ->and($resolver->asked)->toBe([])
        ->and(bimRequests($host))->toHaveCount(0)
        ->and(bimFiles())->toBe([]);
})->with([
    'the cloud metadata address' => ['http://169.254.169.254/latest/campus.pdf', '169.254.169.254'],
    'IPv6 loopback' => ['http://[::1]/campus.pdf', '[::1]'],
]);

it('downloads from a public IP address in the URL as it is, without a lookup or a pin', function (): void {
    // Record lookups and the cURL options the file's request is sent with
    $resolver = new FixedHostResolver;
    app()->instance(HostResolver::class, $resolver);
    $pins = [];
    bimFakeBynder(download: 'https://151.101.1.1/o/campus.pdf', file: static function (Request $request, array $options) use (&$pins) {
        $pins[] = $options['curl'] ?? null;

        return Http::response(bimImage());
    });

    // Import
    $result = bimImporter()->import('A1B2C3D4-0000-4000-8000-000000000001');

    // Expect the file saved with no lookup and no pin
    expect($result->asset->path())->toBe('bynder/campus-aerial.pdf')
        ->and($resolver->asked)->toBe([])
        ->and($pins)->toBe([[]]);
});

it('refuses a host that does not resolve, and saves nothing', function (): void {
    // Resolve the file's host to nothing
    app()->instance(HostResolver::class, new FixedHostResolver(['files.example.test' => []]));
    bimFakeBynder();

    // Expect the refusal naming the host, and no request for the file
    expect(bimThrown()?->getMessage())->toBe('The file of the Bynder asset A1B2C3D4-0000-4000-8000-000000000001 is served from files.example.test, which could not be resolved. Nothing was saved.')
        ->and(bimRequests('files.example.test'))->toHaveCount(0)
        ->and(bimFiles())->toBe([]);
});

it('follows a redirect to a public host, checking and pinning it too', function (string $location, string $next): void {
    // Redirect the file once, and record each request's pin
    $resolver = new FixedHostResolver(['cdn.example.test' => ['151.101.65.1']]);
    app()->instance(HostResolver::class, $resolver);
    $seen = [];
    bimFakeBynder(download: 'https://files.example.test/o/campus.pdf?signature=abc', file: static function (Request $request, array $options) use (&$seen, $location) {
        $seen[] = [$request->url(), bimPin($options)];

        return count($seen) === 1 ? Http::response('', 302, ['Location' => $location]) : Http::response(bimImage());
    });

    // Import
    $result = bimImporter()->import('A1B2C3D4-0000-4000-8000-000000000001');

    // Expect the file saved from where the redirect led, both hops pinned
    expect($result->asset->path())->toBe('bynder/campus-aerial.pdf')
        ->and(array_column($seen, 0))->toBe(['https://files.example.test/o/campus.pdf?signature=abc', $next])
        ->and($seen[1][1])->toBe([str_contains($next, 'cdn.') ? 'cdn.example.test:443:151.101.65.1' : 'files.example.test:443:151.101.1.1'])
        ->and(bimTemporaryFiles())->toBe([]);
})->with([
    'another host' => ['https://cdn.example.test/x/campus.pdf', 'https://cdn.example.test/x/campus.pdf'],
    'scheme-relative' => ['//cdn.example.test/x/campus.pdf', 'https://cdn.example.test/x/campus.pdf'],
    'an absolute path' => ['/x/campus.pdf', 'https://files.example.test/x/campus.pdf'],
    'a relative path' => ['next/campus.pdf', 'https://files.example.test/o/next/campus.pdf'],
    'a query alone' => ['?signature=def', 'https://files.example.test/o/campus.pdf?signature=def'],
    'a fragment alone' => ['#part', 'https://files.example.test/o/campus.pdf?signature=abc'],
    'an uppercase scheme' => ['HTTPS://cdn.example.test/x/campus.pdf', 'https://cdn.example.test/x/campus.pdf'],
]);

it('refuses a redirect to a host that is not public, and leaves nothing behind', function (string $location, string $host): void {
    // Redirect the file to an internal host
    app()->instance(HostResolver::class, new FixedHostResolver(['internal.example.test' => ['10.0.0.8']]));
    bimFakeBynder(file: static fn (): mixed => Http::response('moved', 302, ['Location' => $location]));

    // Expect the refusal naming the host, only the first hop requested, and nothing left anywhere
    expect(bimThrown()?->getMessage())->toBe("The file of the Bynder asset A1B2C3D4-0000-4000-8000-000000000001 is served from {$host}, which is not a public address, so it was not downloaded. Nothing was saved.")
        ->and(bimRequests('files.example.test'))->toHaveCount(1)
        ->and(bimRequests('internal.example.test'))->toHaveCount(0)
        ->and(bimRequests('169.254.169.254'))->toHaveCount(0)
        ->and(bimFiles())->toBe([])
        ->and(bimTemporaryFiles())->toBe([])
        ->and(AssetImporter::existing(bimContainer(), 'A1B2C3D4-0000-4000-8000-000000000001'))->toBeNull();
})->with([
    'a name resolving to a private address' => ['https://internal.example.test/campus.pdf', 'internal.example.test'],
    'the cloud metadata address' => ['http://169.254.169.254/latest/meta-data/', '169.254.169.254'],
    'a NAT64 address' => ['http://[64:ff9b::a9fe:a9fe]/latest/meta-data/', '[64:ff9b::a9fe:a9fe]'],
    'a local-use NAT64 address' => ['http://[64:ff9b:1::a9fe:a9fe]/latest/meta-data/', '[64:ff9b:1::a9fe:a9fe]'],
]);

it('refuses a location that is not HTTP or HTTPS with a plain host, without naming it', function (string $download, bool $redirect): void {
    // Record lookups, and give the location as the download, or as a redirect from it
    $resolver = new FixedHostResolver;
    app()->instance(HostResolver::class, $resolver);
    $redirect
        ? bimFakeBynder(file: static fn (): mixed => Http::response('moved', 302, ['Location' => $download]))
        : bimFakeBynder(download: $download);

    // Expect the refusal without the location, a lookup only of the host that redirected, and nothing left anywhere
    expect(bimThrown()?->getMessage())->toBe('The file of the Bynder asset A1B2C3D4-0000-4000-8000-000000000001 is served from a location that is not an HTTP or HTTPS address with a plain host name, so it was not downloaded. Nothing was saved.')
        ->and($resolver->asked)->toBe($redirect ? ['files.example.test'] : [])
        ->and(bimFiles())->toBe([])
        ->and(bimTemporaryFiles())->toBe([]);
})->with([
    'a file redirect' => ['file:///etc/passwd.pdf', true],
    'an FTP redirect' => ['ftp://files.example.test/campus.pdf', true],
    'a non-ASCII host, which cURL would look up under another name' => ["https://b\u{fc}cher.example.test/campus.pdf", false],
    'a non-ASCII host in a redirect' => ["https://b\u{fc}cher.example.test/campus.pdf", true],
    'no scheme' => ['//files.example.test/o/campus.pdf', false],
    'no host in a redirect' => ['http:/campus.pdf', true],
]);

it('reports no connection when a redirect leads to a host that cannot be reached', function (): void {
    // Redirect the file to a host whose connection fails
    bimFakeBynder(file: static function (Request $request): mixed {
        if (str_contains($request->url(), 'cdn.example.test')) {
            throw new ConnectionException('cURL error 7: Failed to connect to cdn.example.test');
        }

        return Http::response('', 302, ['Location' => 'https://cdn.example.test/x/campus.pdf']);
    });

    // Expect the failure naming no connection, rather than the redirect, and nothing left
    expect(bimThrown()?->getMessage())->toBe('The file of the Bynder asset A1B2C3D4-0000-4000-8000-000000000001 could not be downloaded (no connection). Nothing was saved.')
        ->and(bimFiles())->toBe([])
        ->and(bimTemporaryFiles())->toBe([]);
});

it('stops after five redirects, and saves nothing', function (): void {
    // Redirect the file to itself every time
    bimFakeBynder(file: static fn (): mixed => Http::response('', 302, ['Location' => '/o/again.pdf']));

    // Expect the first request and five redirects, then the failure naming the redirect, and nothing left
    expect(bimThrown()?->getMessage())->toBe('The file of the Bynder asset A1B2C3D4-0000-4000-8000-000000000001 could not be downloaded (HTTP 302). Nothing was saved.')
        ->and(bimRequests('files.example.test'))->toHaveCount(6)
        ->and(bimFiles())->toBe([])
        ->and(bimTemporaryFiles())->toBe([]);
});

it('treats a redirect with no location as the answer, and saves nothing', function (): void {
    // Answer the file with a redirect that names nowhere
    bimFakeBynder(file: Http::response('', 302));

    // Expect one request and the failure naming the redirect
    expect(bimThrown()?->getMessage())->toBe('The file of the Bynder asset A1B2C3D4-0000-4000-8000-000000000001 could not be downloaded (HTTP 302). Nothing was saved.')
        ->and(bimRequests('files.example.test'))->toHaveCount(1)
        ->and(bimTemporaryFiles())->toBe([]);
});

it('resolves a relative redirect against a URL on its own port', function (): void {
    // Redirect from a URL on its own port to an absolute path
    $seen = [];
    bimFakeBynder(download: 'https://files.example.test:8443/o/campus.pdf', file: static function (Request $request) use (&$seen) {
        $seen[] = $request->url();

        return count($seen) === 1 ? Http::response('', 302, ['Location' => '/x/campus.pdf']) : Http::response(bimImage());
    });

    // Import
    bimImporter()->import('A1B2C3D4-0000-4000-8000-000000000001');

    // Expect the redirect to keep the port
    expect($seen)->toBe(['https://files.example.test:8443/o/campus.pdf', 'https://files.example.test:8443/x/campus.pdf']);
});

it('resolves a relative redirect against a URL with no path, and a fragment redirect without the fragment it came with', function (): void {
    // Redirect to a URL with no path, which redirects to a relative name, which redirects to a fragment
    $answers = [
        Http::response('', 302, ['Location' => 'https://cdn.example.test']),
        Http::response('', 302, ['Location' => 'campus.pdf#old']),
        Http::response('', 302, ['Location' => '#part']),
        Http::response(bimImage()),
    ];
    $seen = [];
    bimFakeBynder(download: 'https://files.example.test/o/campus.pdf', file: static function (Request $request) use (&$seen, &$answers): ?PromiseInterface {
        $seen[] = $request->url();

        return array_shift($answers);
    });

    // Import
    bimImporter()->import('A1B2C3D4-0000-4000-8000-000000000001');

    // Expect the name resolved against the root, and the fragment dropped
    expect($seen)->toBe([
        'https://files.example.test/o/campus.pdf',
        'https://cdn.example.test',
        'https://cdn.example.test/campus.pdf#old',
        'https://cdn.example.test/campus.pdf',
    ]);
});
