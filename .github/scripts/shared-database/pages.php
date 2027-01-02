<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

// What an anonymous visitor gets of the same content, three times, so that the last answers come from a cache
$state = json_decode((string)file_get_contents(getenv('RESULTS') . '/state.json'), true);
$get = static function (string $url, string $accept): array {
    $context = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 120, 'header' => "Accept: $accept"]]);
    for ($i = 0; $i < 3; ++$i) {
        $body = (string)file_get_contents($url, false, $context);
        $status = http_get_last_response_headers()[0] ?? 'no answer';
    }

    return [$status, $body];
};

[$status, $body] = $get("http://127.0.0.1:8001/site/content/view/full/{$state['location']}", 'text/html');
if (!str_contains($status, ' 200') || !str_contains($body, $argv[1])) {
    file_put_contents(getenv('RESULTS') . '/page-exponential.html', $body);
    exit("The page of Exponential does not show \"$argv[1]\" ($status)\n");
}
echo "ok     the page of Exponential shows \"$argv[1]\"\n";

[$status, $body] = $get("http://127.0.0.1:8000/api/ibexa/v2/content/objects/{$state['content']}", 'application/vnd.ibexa.api.ContentInfo+json');
$name = json_decode($body, true)['Content']['Name'] ?? null;
if (!str_contains($status, ' 200') || $name !== $argv[2]) {
    file_put_contents(getenv('RESULTS') . '/page-platform.json', $body);
    exit('The platform answers with the name ' . json_encode($name) . ", not \"$argv[2]\" ($status)\n");
}
echo "ok     the platform answers with the name \"$argv[2]\"\nCHECKS 2\n";
