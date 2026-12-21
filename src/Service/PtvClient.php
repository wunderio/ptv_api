<?php

namespace Drupal\ptv_api\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Serialization\Json;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\key\Exception\KeyValueNotRetrievedException;
use Drupal\key\KeyRepositoryInterface;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Query;
use Psr\Log\LoggerInterface;

/**
 * PTV client to handle requests to API and authentication.
 */
class PtvClient {

  const PTV_BASE_URI_PRODUCTION = 'https://api-gw.palvelutietovaranto.suomi.fi/api/v12/';
  const PTV_BASE_URI_TRAINING = 'https://api-gw.palvelutietovaranto.trn.suomi.fi/api/v12/';

  /**
   * Absolute upper bound on paginated fetches (safety net).
   */
  const MAX_PAGES_HARD_LIMIT = 500;

  /**
   * Seconds the default snapshot time is kept behind the request time.
   *
   * Keeps the snapshot safely in the past even if our clock runs slightly
   * ahead of the PTV servers. Content published within this window is picked
   * up by the next run.
   */
  const SNAPSHOT_SAFETY_MARGIN = 60;

  /**
   * Available base URI options keyed by URI.
   */
  const BASE_URI_OPTIONS = [
    self::PTV_BASE_URI_PRODUCTION => 'Production (palvelutietovaranto.suomi.fi)',
    self::PTV_BASE_URI_TRAINING => 'Training (palvelutietovaranto.trn.suomi.fi)',
  ];

  /**
   * Constructs the PtvClient service.
   *
   * @param \GuzzleHttp\ClientInterface $httpClient
   *   The HTTP client.
   * @param \Psr\Log\LoggerInterface $logger
   *   The logger channel.
   * @param \Drupal\Core\Cache\CacheBackendInterface $cache
   *   The cache backend for ptv_bin.
   * @param \Drupal\key\KeyRepositoryInterface $keyRepository
   *   The key repository service.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory service.
   */
  public function __construct(
    protected readonly ClientInterface $httpClient,
    protected readonly LoggerInterface $logger,
    protected readonly CacheBackendInterface $cache,
    protected readonly KeyRepositoryInterface $keyRepository,
    protected readonly TimeInterface $time,
    protected readonly ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Returns the configured base URI, falling back to training.
   *
   * @return string
   *   The base URI for the PTV API.
   */
  protected function getBaseUri(): string {
    $uri = $this->configFactory->get('ptv_api.settings')->get('base_uri');
    if ($uri && isset(self::BASE_URI_OPTIONS[$uri])) {
      return $uri;
    }
    return self::PTV_BASE_URI_TRAINING;
  }

  /**
   * Fetches postal code info from the PTV
   *
   * @param string $postalCode
   *   The postal code to look up (e.g. '99100').
   *
   * @return array
   *   Array of postal codes that matches query.
   *   https://docs.palvelutietovaranto.suomi.fi/api-documentation/v12/#tag/postal-codes/GET/api/v12/postal-codes
   */
  public function getPostalCodeInfo(string $postalCode, ?int $maxPages = NULL): array {
    $params = [
      "codes" => $postalCode,
    ];
    return $this->paginatedCalls('postal-codes', $params, $maxPages);
  }

  /**
   * Searches for services using the PTV API with paginated results.
   *
   * @param array $params
   *   The query parameters for the service search.
   * @param int|null $maxPages
   *   Maximum number of pages to fetch. NULL for all (up to hard limit).
   */
  public function serviceSearch(array $params, ?int $maxPages = NULL): array {
    return $this->paginatedCalls('service/search', $this->withSnapshot($params), $maxPages);
  }

  /**
   * Searches for service channels using the PTV API with paginated results.
   *
   * @param array $params
   *   The query parameters for the service search.
   * @param int|null $maxPages
   *   Maximum number of pages to fetch. NULL for all (up to hard limit).
   */
  public function serviceChannelSearch(array $params, ?int $maxPages = NULL): array {
    return $this->paginatedCalls('service-channel/search', $this->withSnapshot($params), $maxPages);
  }

  /**
   * Searches for connections using the PTV API with paginated results.
   *
   * @param array $params
   *   The query parameters for the service search.
   * @param int|null $maxPages
   *   Maximum number of pages to fetch. NULL for all (up to hard limit).
   */
  public function connectionSearch(array $params, ?int $maxPages = NULL): array {
    return $this->paginatedCalls('connection/search', $this->withSnapshot($params), $maxPages);
  }

  /**
   * Pins search params to a single point in time.
   *
   * PTV paging is not stable while content is archived or restored between
   * page requests: items can be returned twice or skipped. A skipped item is
   * rolled back by `drush migrate:import --sync`. Fetching every page with
   * the same snapshotAtTimestamp returns a consistent result set.
   *
   * The default snapshot is derived from the request time, so it is the same
   * for every call in one PHP process (count, --sync pre-pass and import of a
   * drush command) and those calls share cached pages. A caller-supplied
   * snapshotAtTimestamp is kept as is.
   *
   * Only use for endpoints that support snapshotAtTimestamp (service,
   * service-channel and connection search; not postal-codes).
   *
   * @param array $params
   *   The query parameters.
   *
   * @return array
   *   The query parameters with snapshotAtTimestamp set.
   *
   * @see https://docs.palvelutietovaranto.suomi.fi/api-documentation/v12/
   */
  protected function withSnapshot(array $params): array {
    $params['snapshotAtTimestamp'] ??= gmdate('Y-m-d\TH:i:s\Z', $this->time->getRequestTime() - self::SNAPSHOT_SAFETY_MARGIN);
    return $params;
  }

  /**
   * Fetches ontology terms by URI.
   *
   * @param string[] $uris
   *   Ontology term URIs, e.g. 'http://www.yso.fi/onto/koko/p84248'.
   *
   * @return array
   *   Ontology term items keyed by URI.
   *   https://docs.palvelutietovaranto.suomi.fi/api-documentation/v12/#tag/ontology-terms/GET/api/v12/ontology-terms
   */
  public function getOntologyTerms(array $uris): array {
    $terms = [];
    // The API accepts at most 20 URIs per request.
    foreach (array_chunk(array_values(array_unique($uris)), 20) as $chunk) {
      foreach ($this->paginatedCalls('ontology-terms', ['uris' => $chunk]) as $item) {
        $terms[$item['uri']] = $item;
      }
    }
    return $terms;
  }

  /**
   * Fetches target groups by code.
   *
   * @param string[] $codes
   *   Target group codes, e.g. 'KR3'.
   *
   * @return array
   *   Target group items keyed by code.
   *   https://docs.palvelutietovaranto.suomi.fi/api-documentation/v12/#tag/target-groups/GET/api/v12/target-groups
   */
  public function getTargetGroups(array $codes): array {
    $groups = [];
    // The API accepts at most 20 codes per request.
    foreach (array_chunk(array_values(array_unique($codes)), 20) as $chunk) {
      foreach ($this->paginatedCalls('target-groups', ['codes' => $chunk]) as $item) {
        $groups[$item['code']] = $item;
      }
    }
    return $groups;
  }

  /**
   * Fetches service classes by code.
   *
   * @param string[] $codes
   *   Service class codes, e.g. 'P9'.
   *
   * @return array
   *   Service class items keyed by code.
   *   https://docs.palvelutietovaranto.suomi.fi/api-documentation/v12/#tag/service-classes/GET/api/v12/service-classes
   */
  public function getServiceClasses(array $codes): array {
    $classes = [];
    // The API accepts at most 20 codes per request.
    foreach (array_chunk(array_values(array_unique($codes)), 20) as $chunk) {
      foreach ($this->paginatedCalls('service-classes', ['codes' => $chunk]) as $item) {
        $classes[$item['code']] = $item;
      }
    }
    return $classes;
  }

  /**
   * Fetches all region codes.
   *
   * @return array
   *   Region items keyed by code. Each item has 'code', 'isValid',
   *   'name' (keyed by language) and 'municipalities' (municipality codes).
   *   https://docs.palvelutietovaranto.suomi.fi/api-documentation/v12/#tag/region-codes/GET/api/v12/region-codes
   */
  public function getRegionCodes(): array {
    return array_column($this->paginatedCalls('region-codes', []), NULL, 'code');
  }

  /**
   * Fetches all municipality codes.
   *
   * @return array
   *   Municipality items keyed by code. Each item has 'code', 'isValid' and
   *   'name' (keyed by language).
   *   https://docs.palvelutietovaranto.suomi.fi/api-documentation/v12/#tag/municipality-codes/GET/api/v12/municipality-codes
   */
  public function getMunicipalityCodes(): array {
    return array_column($this->paginatedCalls('municipality-codes', []), NULL, 'code');
  }

  /**
   * Fetch a single service by content ID.
   *
   * @param string $content_id
   *   The PTV content ID of the service.
   *
   * @return array
   *   The decoded JSON response for the service, or an empty array on failure.
   */
  public function getService(string $content_id): array {
    return $this->cachedPtvRequest('GET', 'service/' . $content_id, []);
  }

  /**
   * Fetches a single service channel by its content ID.
   *
   * @param string $content_id
   *   The PTV content ID of the service channel.
   *
   * @return array
   *   The decoded JSON response for the service channel, or an empty array on failure.
   */
  public function getServiceChannel(string $content_id): array {
    return $this->cachedPtvRequest('GET', 'service-channel/' . $content_id, []);
  }

  /**
   * Fetches a single general description by its content ID.
   *
   * @param string $content_id
   *   The PTV content ID of the general description.
   *
   * @return array
   *   The decoded JSON response for the general description, or an empty
   *   array on failure.
   *
   * @see https://docs.palvelutietovaranto.suomi.fi/api-documentation/v12/#tag/general-description/GET/api/v12/general-description/{contentId}
   */
  public function getGeneralDescription(string $content_id): array {
    return $this->cachedPtvRequest('GET', 'general-description/' . $content_id, []);
  }

  /**
   * Handles paginated API calls, fetching all pages and merging results.
   *
   * @param string $url
   *   The PTV endpoint path (relative to the base URI).
   * @param array $params
   *   The query parameters. 'page' and 'pageSize' can be overridden.
   * @param int|null $maxPages
   *   Optional cap on the number of pages to fetch. When NULL, the hard
   *   limit (self::MAX_PAGES_HARD_LIMIT) is used to prevent runaway loops
   *   when callers pass empty/unfiltered queries.
   *
   * @throws \RuntimeException
   *   When a page request fails. Returning a partial list instead would make
   *   `drush migrate:import --sync` roll back every item on the missing pages.
   */
  protected function paginatedCalls(string $url, array $params, ?int $maxPages = NULL): array {
    $params['page'] = $params['page'] ?? 0;
    $params['pageSize'] = $params['pageSize'] ?? 100;

    // Safety net: never fetch more than the hard limit, even if caller
    // requests "all". Debug/UI callers should pass a small $maxPages.
    $effectiveCap = self::MAX_PAGES_HARD_LIMIT;
    if ($maxPages !== NULL && $maxPages > 0) {
      $effectiveCap = min($maxPages, self::MAX_PAGES_HARD_LIMIT);
    }

    $total_pages = 1;
    $items = [];
    $pages_fetched = 0;

    while ($params['page'] < $total_pages && $pages_fetched < $effectiveCap) {
      $params['page']++;
      // PTV expects array parameters as repeated keys (uris=a&uris=b), not
      // PHP style (uris[0]=a), which it silently ignores.
      $call = $this->cachedPtvRequest('GET', $url, ['query' => Query::build($params)]);
      // totalPages and items are required in every PTV paginated response,
      // so their absence means the request failed.
      if (!isset($call['totalPages'], $call['items'])) {
        throw new \RuntimeException(sprintf(
          'PTV paginated call to %s failed on page %d (params: %s).',
          $url,
          $params['page'],
          Json::encode($params),
        ));
      }
      $items = [...$items, ...$call['items']];
      $total_pages = $call['totalPages'];
      $pages_fetched++;
    }

    if ($pages_fetched >= $effectiveCap && $params['page'] < $total_pages) {
      $this->logger->warning(
        'PTV paginated call to @url stopped at cap @cap of @total pages (params: @params).',
        [
          '@url' => $url,
          '@cap' => $effectiveCap,
          '@total' => $total_pages,
          '@params' => Json::encode($params),
        ]
      );
    }

    return $items;
  }

  /**
   * Builds PTV options with auth and delegates to the generic cached request.
   *
   * @param string $method
   *   The HTTP method.
   * @param string $uri
   *   The PTV endpoint path (appended to the base URI).
   * @param array $options
   *   Guzzle request options.
   *
   * @return array
   *   The decoded JSON response, or an empty array on failure.
   */
  protected function cachedPtvRequest(string $method, string $uri, array $options): array {
    $keyId = $this->configFactory->get('ptv_api.settings')->get('api_key');
    $key = $keyId ? $this->keyRepository->getKey($keyId) : NULL;

    if (!$key) {
      $this->logger->error('PTV API key is not configured. Visit /admin/config/services/ptv-api to set it.');
      throw new KeyValueNotRetrievedException();
    }

    $options['headers']['Accept'] = 'application/json';
    $options['headers']['x-api-key'] = $key->getKeyValue();

    return $this->cachedRequest($method, $this->getBaseUri() . $uri, $options);
  }

  /**
   * Generic cached HTTP request.
   *
   * @param string $method
   *   The HTTP method.
   * @param string $url
   *   The full URL to request.
   * @param array $options
   *   Guzzle request options.
   * @param int $ttl
   *   Cache lifetime in seconds. Defaults to 4 hours.
   *
   * @return array
   *   The decoded JSON response, or an empty array on failure.
   */
  protected function cachedRequest(string $method, string $url, array $options, int $ttl = 60 * 60 * 4): array {
    $hash = md5($method . '_' . $url . '/' . Json::encode($options));
    $cached = $this->cache->get($hash);

    if ($cached !== FALSE) {
      return $cached->data;
    }

    try {
      $response = $this->httpClient->request($method, $url, $options);
      $data = Json::decode($response->getBody(), TRUE) ?? [];
    }
    catch (RequestException $e) {
      $this->logger->error($e);
      // Do not cache failures, so the next call retries the request.
      return [];
    }

    $expire = $this->time->getCurrentTime() + $ttl;
    $this->cache->set($hash, $data, $expire, ['ptv_bin']);

    return $data;
  }

}
