<?php

namespace Anibalealvarezs\MailchimpApi\Services\Marketing;

use Carbon\Carbon;
use Anibalealvarezs\ApiSkeleton\Clients\BasicClient;
use Anibalealvarezs\ApiSkeleton\Enums\AuthType;
use Anibalealvarezs\ApiSkeleton\Enums\EncodingMethod;
use Anibalealvarezs\MailchimpApi\Support\MailchimpErrorClassifier;
use Exception;
use GuzzleHttp\Exception\GuzzleException;

class MarketingApi extends BasicClient
{
    /**
     * @param string|null $apiKey
     * @param string $serverPrefix
     * @param \GuzzleHttp\Client|null $guzzleClient
     * @param string|null $accessToken
     * @throws GuzzleException
     * @throws Exception
     */
    public function __construct(
        ?string $apiKey = null,
        string $serverPrefix = 'us1',
        ?\GuzzleHttp\Client $guzzleClient = null,
        ?string $accessToken = null,
    ) {
        $defaultHeaders = [];
        $token = '';
        $authType = AuthType::basic;

        if ($accessToken) {
            $authType = AuthType::bearerToken;
            $token = $accessToken;
            $defaultHeaders['Authorization'] = 'Bearer ' . $accessToken;
        }

        parent::__construct(
            baseUrl: 'https://' . $serverPrefix . '.api.mailchimp.com/3.0/',
            username: 'whatever',
            password: (string)($apiKey ?: ($accessToken ?: 'dummy')),
            encodingMethod: EncodingMethod::base64,
            defaultHeaders: $defaultHeaders,
            delayHeader: "X-Rate-Limit-Reset",
            guzzleClient: $guzzleClient,
        );

        if ($accessToken) {
            $this->setAuthType(AuthType::bearerToken);
            $this->setToken($token);
        }

        $this->setResponseErrorDetector('detail');
        $this->setErrorMessageParser(fn ($data) => $data['detail'] ?? ($data['title'] ?? json_encode($data)));
        $this->setRateLimitDetector([MailchimpErrorClassifier::class, 'isRetryable']);
    }

    /**
     * @return array
     * @throws GuzzleException
     */
    public function ping(): array
    {
        $response = $this->performRequest(
            method: "GET",
            endpoint: "ping",
        );
        return json_decode($response->getBody()->getContents(), true);
    }

    /**
     * Get details about the authenticated Mailchimp account (GET /3.0/).
     *
     * @return array
     * @throws GuzzleException
     */
    public function getRoot(): array
    {
        $response = $this->performRequest(
            method: "GET",
            endpoint: "",
        );
        return json_decode($response->getBody()->getContents(), true);
    }

    // =========================================================================
    // LISTS / AUDIENCES
    // =========================================================================

    /**
     * @param int $count
     * @param int $offset
     * @param bool $hasEcommerceStore
     * @param bool $includeTotalContacts
     * @param string $sortField
     * @param string $sortDir
     * @return array
     * @throws GuzzleException
     */
    public function getListsInfo(
        int $count = 1000,
        int $offset = 0,
        ?bool $hasEcommerceStore = false,
        bool $includeTotalContacts = true,
        string $sortField = "date_created",
        string $sortDir = "DESC",
    ): array {
        $query = [
            "count" => $count,
            "offset" => $offset,
            "include_total_contacts" => $includeTotalContacts,
            "sort_field" => $sortField,
            "sort_dir" => $sortDir,
        ];
        if ($hasEcommerceStore !== null) {
            $query['has_ecommerce_store'] = $hasEcommerceStore;
        }
        $response = $this->performRequest(
            method: "GET",
            endpoint: "lists",
            query: $query,
        );
        return json_decode($response->getBody()->getContents(), true);
    }

    /**
     * @param callable $callback
     * @param bool $hasEcommerceStore
     * @param bool $includeTotalContacts
     * @param string $sortField
     * @param string $sortDir
     * @param int $batchSize
     * @return void
     * @throws GuzzleException
     */
    public function getAllListsInfoAndProcess(
        callable $callback,
        bool $hasEcommerceStore = false,
        bool $includeTotalContacts = true,
        string $sortField = "date_created",
        string $sortDir = "DESC",
        int $batchSize = 1000,
    ): void {
        $offset = 0;

        do {
            $response = $this->getListsInfo(
                count: $batchSize,
                offset: $offset,
                hasEcommerceStore: $hasEcommerceStore,
                includeTotalContacts: $includeTotalContacts,
                sortField: $sortField,
                sortDir: $sortDir
            );
            if (!empty($response['lists'])) {
                $callback($response['lists']);
            }
            $totalItems = $response['total_items'] ?? $batchSize + $offset;
            $offset += $batchSize;
        } while ($totalItems > $offset);
    }

    /**
     * @param bool $hasEcommerceStore
     * @param bool $includeTotalContacts
     * @param string $sortField
     * @param string $sortDir
     * @param int|null $loopLimit
     * @return array
     * @throws GuzzleException
     */
    public function getAllListsInfo(
        bool $hasEcommerceStore = false,
        bool $includeTotalContacts = true,
        string $sortField = "date_created",
        string $sortDir = "DESC",
        ?int $loopLimit = null,
    ): array {
        $lists = [];
        $loops = 0;

        $this->getAllListsInfoAndProcess(
            callback: function ($batch) use (&$lists, &$loops, $loopLimit) {
                if (is_null($loopLimit) || $loops < $loopLimit) {
                    $lists = [...$lists, ...$batch];
                    $loops++;
                }
            },
            hasEcommerceStore: $hasEcommerceStore,
            includeTotalContacts: $includeTotalContacts,
            sortField: $sortField,
            sortDir: $sortDir,
            batchSize: 1000
        );

        return [
            'total_items' => count($lists),
            'lists' => $lists
        ];
    }

    // =========================================================================
    // LIST MEMBERS / CONTACTS
    // =========================================================================

    /**
     * @param string|null $listId
     * @param string|null $listName
     * @param int $count
     * @param int $offset
     * @param array $fields
     * @param string|null $status
     * @param string $sortField
     * @param string $sortDir
     * @param bool $vip_only
     * @param string|null $unsubscribedSince
     * @return array
     * @throws GuzzleException
     * @throws Exception
     */
    public function getListMembersInfo(
        ?string $listId = null,
        ?string $listName = null,
        int $count = 1000,
        int $offset = 0,
        array $fields = [
            'members.id','members.email_address','members.unique_email_id','members.contact_id','members.full_name',
            'members.web_id', 'members.status', 'members.consents_to_one_to_one_messaging', 'members.sms_phone_number',
            'members.sms_subscription_status', 'members.stats','members.timestamp_signup','members.timestamp_opt','members.vip',
            'members.location.country_code','members.location.timezone','members.location.region','members.tags_count',
            'members.tags','list_id','total_items',
        ],
        ?string $status = "subscribed",
        string $sortField = "timestamp_opt",
        string $sortDir = "DESC",
        bool $vip_only = false,
        string $unsubscribedSince = null,
    ): array {
        if ($listId === null && $listName === null) {
            throw new Exception("Either listId or listName must be provided.");
        }
        if ($listId === null) {
            $lists = $this->getAllListsInfo();
            $list = array_filter($lists['lists'], function ($list) use ($listName) {
                return $list['name'] === $listName;
            });
            if (count($list) === 0) {
                throw new Exception("List with name ".$listName." not found.");
            }
            $listId = $list[0]['id'];
        }
        $query = [
            "count" => $count,
            "offset" => $offset,
            "sort_field" => $sortField,
            "sort_dir" => $sortDir,
            "vip_only" => $vip_only,
        ];
        if ($status !== null) {
            $query['status'] = $status;
        }
        if (count($fields) > 0) {
            $query['fields'] = implode(",", $fields);
        }
        if ($unsubscribedSince !== null) {
            if ($status !== 'unsubscribed') {
                throw new Exception("Status must equal 'unsubscribed' in order to use the 'unsubscribedSince' param");
            }
            $query['unsubscribed_since'] = Carbon::parse($unsubscribedSince)->format('Y-m-d');
        }
        $response = $this->performRequest(
            method: "GET",
            endpoint: "lists/".$listId."/members",
            query: $query,
        );
        return json_decode($response->getBody()->getContents(), true);
    }

    /**
     * @param callable $callback
     * @param string|null $listId
     * @param string|null $listName
     * @param array $fields
     * @param string|null $status
     * @param string $sortField
     * @param string $sortDir
     * @param bool $vip_only
     * @param string|null $unsubscribedSince
     * @param int $batchSize
     * @return void
     * @throws GuzzleException
     * @throws Exception
     */
    public function getAllListMembersInfoAndProcess(
        callable $callback,
        ?string $listId = null,
        ?string $listName = null,
        array $fields = [
            'members.id','members.email_address','members.unique_email_id','members.contact_id','members.full_name',
            'members.web_id', 'members.status', 'members.consents_to_one_to_one_messaging', 'members.sms_phone_number',
            'members.sms_subscription_status', 'members.stats','members.timestamp_signup','members.timestamp_opt','members.vip',
            'members.location.country_code','members.location.timezone','members.location.region','members.tags_count',
            'members.tags','list_id','total_items',
        ],
        ?string $status = "subscribed",
        string $sortField = "timestamp_opt",
        string $sortDir = "DESC",
        bool $vip_only = false,
        string $unsubscribedSince = null,
        int $batchSize = 1000,
    ): void {
        $offset = 0;

        do {
            $response = $this->getListMembersInfo(
                listId: $listId,
                listName: $listName,
                count: $batchSize,
                offset: $offset,
                fields: $fields,
                status: $status,
                sortField: $sortField,
                sortDir: $sortDir,
                vip_only: $vip_only,
                unsubscribedSince: $unsubscribedSince,
            );
            if (!empty($response['members'])) {
                $callback($response['members']);
            }
            $totalItems = $response['total_items'] ?? $batchSize + $offset;
            $offset += $batchSize;
        } while ($totalItems > $offset);
    }

    /**
     * @param string|null $listId
     * @param string|null $listName
     * @param array $fields
     * @param string|null $status
     * @param string $sortField
     * @param string $sortDir
     * @param bool $vip_only
     * @param string|null $unsubscribedSince
     * @param int|null $loopLimit
     * @return array
     * @throws GuzzleException
     * @throws Exception
     */
    public function getAllListMembersInfo(
        ?string $listId = null,
        ?string $listName = null,
        array $fields = [
            'members.id','members.email_address','members.unique_email_id','members.contact_id','members.full_name',
            'members.web_id', 'members.status', 'members.consents_to_one_to_one_messaging', 'members.sms_phone_number',
            'members.sms_subscription_status', 'members.stats','members.timestamp_signup','members.timestamp_opt','members.vip',
            'members.location.country_code','members.location.timezone','members.location.region','members.tags_count',
            'members.tags','list_id','total_items',
        ],
        ?string $status = "subscribed",
        string $sortField = "timestamp_opt",
        string $sortDir = "DESC",
        bool $vip_only = false,
        string $unsubscribedSince = null,
        ?int $loopLimit = null,
    ): array {
        $members = [];
        $loops = 0;

        $this->getAllListMembersInfoAndProcess(
            callback: function ($batch) use (&$members, &$loops, $loopLimit) {
                if (is_null($loopLimit) || $loops < $loopLimit) {
                    $members = [...$members, ...$batch];
                    $loops++;
                }
            },
            listId: $listId,
            listName: $listName,
            fields: $fields,
            status: $status,
            sortField: $sortField,
            sortDir: $sortDir,
            vip_only: $vip_only,
            unsubscribedSince: $unsubscribedSince,
            batchSize: 1000
        );

        return [
            'total_items' => count($members),
            'members' => $members
        ];
    }

    // =========================================================================
    // CAMPAIGNS
    // =========================================================================

    /**
     * @param int $count
     * @param int $offset
     * @param string|null $status
     * @param string $sortField
     * @param string $sortDir
     * @return array
     * @throws GuzzleException
     */
    public function getCampaigns(
        int $count = 1000,
        int $offset = 0,
        ?string $status = null,
        string $sortField = "create_time",
        string $sortDir = "DESC",
        ?string $type = null,
    ): array {
        $query = [
            "count" => $count,
            "offset" => $offset,
            "sort_field" => $sortField,
            "sort_dir" => $sortDir,
        ];
        if ($status) {
            $query['status'] = $status;
        }
        if ($type) {
            $query['type'] = $type;
        }
        $response = $this->performRequest(
            method: "GET",
            endpoint: "campaigns",
            query: $query,
        );
        return json_decode($response->getBody()->getContents(), true);
    }

    /**
     * @param callable $callback
     * @param string|null $status
     * @param string $sortField
     * @param string $sortDir
     * @param int $batchSize
     * @param string|null $type
     * @return void
     * @throws GuzzleException
     */
    public function getAllCampaignsAndProcess(
        callable $callback,
        ?string $status = null,
        string $sortField = "create_time",
        string $sortDir = "DESC",
        int $batchSize = 1000,
        ?string $type = null,
    ): void {
        $offset = 0;

        do {
            $response = $this->getCampaigns(
                count: $batchSize,
                offset: $offset,
                status: $status,
                sortField: $sortField,
                sortDir: $sortDir,
                type: $type,
            );
            if (!empty($response['campaigns'])) {
                $callback($response['campaigns']);
            }
            $totalItems = $response['total_items'] ?? $batchSize + $offset;
            $offset += $batchSize;
        } while ($totalItems > $offset);
    }

    /**
     * @param string|null $status
     * @param string $sortField
     * @param string $sortDir
     * @param int|null $loopLimit
     * @param string|null $type
     * @return array
     * @throws GuzzleException
     */
    public function getAllCampaigns(
        ?string $status = null,
        string $sortField = "create_time",
        string $sortDir = "DESC",
        ?int $loopLimit = null,
        ?string $type = null,
    ): array {
        $campaigns = [];
        $loops = 0;

        $this->getAllCampaignsAndProcess(
            callback: function ($batch) use (&$campaigns, &$loops, $loopLimit) {
                if (is_null($loopLimit) || $loops < $loopLimit) {
                    $campaigns = [...$campaigns, ...$batch];
                    $loops++;
                }
            },
            status: $status,
            sortField: $sortField,
            sortDir: $sortDir,
            batchSize: 1000,
            type: $type,
        );

        return [
            'total_items' => count($campaigns),
            'campaigns' => $campaigns
        ];
    }

    // =========================================================================
    // CAMPAIGN REPORTS & EVENT ACTIVITY STREAMS (PLAN-03)
    // =========================================================================

    /**
     * GET /reports/{campaign_id}/email-activity
     *
     * @param string $campaignId
     * @param int $count
     * @param int $offset
     * @param string|null $since
     * @return array
     * @throws GuzzleException
     */
    public function getEmailActivity(
        string $campaignId,
        int $count = 1000,
        int $offset = 0,
        ?string $since = null
    ): array {
        $query = [
            'count' => $count,
            'offset' => $offset,
        ];
        if ($since) {
            $query['since'] = $since;
        }

        $response = $this->performRequest(
            method: 'GET',
            endpoint: 'reports/' . $campaignId . '/email-activity',
            query: $query,
        );
        return json_decode($response->getBody()->getContents(), true);
    }

    /**
     * @param string $campaignId
     * @param callable $callback
     * @param int $batchSize
     * @param string|null $since
     * @return void
     * @throws GuzzleException
     */
    public function getAllEmailActivityAndProcess(
        string $campaignId,
        callable $callback,
        int $batchSize = 1000,
        ?string $since = null
    ): void {
        $offset = 0;

        do {
            $response = $this->getEmailActivity(
                campaignId: $campaignId,
                count: $batchSize,
                offset: $offset,
                since: $since
            );
            if (!empty($response['emails'])) {
                $callback($response['emails']);
            }
            $totalItems = $response['total_items'] ?? $batchSize + $offset;
            $offset += $batchSize;
        } while ($totalItems > $offset);
    }

    /**
     * @param string $campaignId
     * @param string|null $since
     * @param int|null $loopLimit
     * @return array
     * @throws GuzzleException
     */
    public function getAllEmailActivity(
        string $campaignId,
        ?string $since = null,
        ?int $loopLimit = null
    ): array {
        $emails = [];
        $loops = 0;

        $this->getAllEmailActivityAndProcess(
            campaignId: $campaignId,
            callback: function ($batch) use (&$emails, &$loops, $loopLimit) {
                if (is_null($loopLimit) || $loops < $loopLimit) {
                    $emails = [...$emails, ...$batch];
                    $loops++;
                }
            },
            batchSize: 1000,
            since: $since
        );

        return [
            'total_items' => count($emails),
            'emails' => $emails
        ];
    }

    /**
     * GET /reports/{campaign_id}/open-details
     * Includes Apple MPP proxy open flags (proxy_open).
     *
     * @param string $campaignId
     * @param int $count
     * @param int $offset
     * @param string|null $since
     * @return array
     * @throws GuzzleException
     */
    public function getOpenDetails(
        string $campaignId,
        int $count = 1000,
        int $offset = 0,
        ?string $since = null
    ): array {
        $query = [
            'count' => $count,
            'offset' => $offset,
        ];
        if ($since) {
            $query['since'] = $since;
        }

        $response = $this->performRequest(
            method: 'GET',
            endpoint: 'reports/' . $campaignId . '/open-details',
            query: $query,
        );
        return json_decode($response->getBody()->getContents(), true);
    }

    /**
     * @param string $campaignId
     * @param callable $callback
     * @param int $batchSize
     * @param string|null $since
     * @return void
     * @throws GuzzleException
     */
    public function getAllOpenDetailsAndProcess(
        string $campaignId,
        callable $callback,
        int $batchSize = 1000,
        ?string $since = null
    ): void {
        $offset = 0;

        do {
            $response = $this->getOpenDetails(
                campaignId: $campaignId,
                count: $batchSize,
                offset: $offset,
                since: $since
            );
            if (!empty($response['members'])) {
                $callback($response['members']);
            }
            $totalItems = $response['total_items'] ?? $batchSize + $offset;
            $offset += $batchSize;
        } while ($totalItems > $offset);
    }

    /**
     * @param string $campaignId
     * @param string|null $since
     * @param int|null $loopLimit
     * @return array
     * @throws GuzzleException
     */
    public function getAllOpenDetails(
        string $campaignId,
        ?string $since = null,
        ?int $loopLimit = null
    ): array {
        $members = [];
        $loops = 0;

        $this->getAllOpenDetailsAndProcess(
            campaignId: $campaignId,
            callback: function ($batch) use (&$members, &$loops, $loopLimit) {
                if (is_null($loopLimit) || $loops < $loopLimit) {
                    $members = [...$members, ...$batch];
                    $loops++;
                }
            },
            batchSize: 1000,
            since: $since
        );

        return [
            'total_items' => count($members),
            'members' => $members
        ];
    }

    /**
     * GET /reports/{campaign_id}/click-details
     *
     * @param string $campaignId
     * @param int $count
     * @param int $offset
     * @return array
     * @throws GuzzleException
     */
    public function getClickDetails(
        string $campaignId,
        int $count = 1000,
        int $offset = 0
    ): array {
        $response = $this->performRequest(
            method: 'GET',
            endpoint: 'reports/' . $campaignId . '/click-details',
            query: ['count' => $count, 'offset' => $offset],
        );
        return json_decode($response->getBody()->getContents(), true);
    }

    /**
     * @param string $campaignId
     * @param callable $callback
     * @param int $batchSize
     * @return void
     * @throws GuzzleException
     */
    public function getAllClickDetailsAndProcess(
        string $campaignId,
        callable $callback,
        int $batchSize = 1000
    ): void {
        $offset = 0;

        do {
            $response = $this->getClickDetails(
                campaignId: $campaignId,
                count: $batchSize,
                offset: $offset
            );
            if (!empty($response['urls_clicked'])) {
                $callback($response['urls_clicked']);
            }
            $totalItems = $response['total_items'] ?? $batchSize + $offset;
            $offset += $batchSize;
        } while ($totalItems > $offset);
    }

    /**
     * @param string $campaignId
     * @param int|null $loopLimit
     * @return array
     * @throws GuzzleException
     */
    public function getAllClickDetails(
        string $campaignId,
        ?int $loopLimit = null
    ): array {
        $links = [];
        $loops = 0;

        $this->getAllClickDetailsAndProcess(
            campaignId: $campaignId,
            callback: function ($batch) use (&$links, &$loops, $loopLimit) {
                if (is_null($loopLimit) || $loops < $loopLimit) {
                    $links = [...$links, ...$batch];
                    $loops++;
                }
            },
            batchSize: 1000
        );

        return [
            'total_items' => count($links),
            'urls_clicked' => $links
        ];
    }

    /**
     * GET /reports/{campaign_id}/click-details/{link_id}/members
     *
     * @param string $campaignId
     * @param string $linkId
     * @param int $count
     * @param int $offset
     * @return array
     * @throws GuzzleException
     */
    public function getClickMembers(
        string $campaignId,
        string $linkId,
        int $count = 1000,
        int $offset = 0
    ): array {
        $response = $this->performRequest(
            method: 'GET',
            endpoint: 'reports/' . $campaignId . '/click-details/' . $linkId . '/members',
            query: ['count' => $count, 'offset' => $offset],
        );
        return json_decode($response->getBody()->getContents(), true);
    }

    /**
     * @param string $campaignId
     * @param string $linkId
     * @param callable $callback
     * @param int $batchSize
     * @return void
     * @throws GuzzleException
     */
    public function getAllClickMembersAndProcess(
        string $campaignId,
        string $linkId,
        callable $callback,
        int $batchSize = 1000
    ): void {
        $offset = 0;

        do {
            $response = $this->getClickMembers(
                campaignId: $campaignId,
                linkId: $linkId,
                count: $batchSize,
                offset: $offset
            );
            if (!empty($response['members'])) {
                $callback($response['members']);
            }
            $totalItems = $response['total_items'] ?? $batchSize + $offset;
            $offset += $batchSize;
        } while ($totalItems > $offset);
    }

    /**
     * @param string $campaignId
     * @param string $linkId
     * @param int|null $loopLimit
     * @return array
     * @throws GuzzleException
     */
    public function getAllClickMembers(
        string $campaignId,
        string $linkId,
        ?int $loopLimit = null
    ): array {
        $members = [];
        $loops = 0;

        $this->getAllClickMembersAndProcess(
            campaignId: $campaignId,
            linkId: $linkId,
            callback: function ($batch) use (&$members, &$loops, $loopLimit) {
                if (is_null($loopLimit) || $loops < $loopLimit) {
                    $members = [...$members, ...$batch];
                    $loops++;
                }
            },
            batchSize: 1000
        );

        return [
            'total_items' => count($members),
            'members' => $members
        ];
    }

    /**
     * GET /reports/{campaign_id}/sent-to
     *
     * @param string $campaignId
     * @param int $count
     * @param int $offset
     * @return array
     * @throws GuzzleException
     */
    public function getSentToMembers(
        string $campaignId,
        int $count = 1000,
        int $offset = 0
    ): array {
        $response = $this->performRequest(
            method: 'GET',
            endpoint: 'reports/' . $campaignId . '/sent-to',
            query: ['count' => $count, 'offset' => $offset],
        );
        return json_decode($response->getBody()->getContents(), true);
    }

    /**
     * @param string $campaignId
     * @param callable $callback
     * @param int $batchSize
     * @return void
     * @throws GuzzleException
     */
    public function getAllSentToMembersAndProcess(
        string $campaignId,
        callable $callback,
        int $batchSize = 1000
    ): void {
        $offset = 0;

        do {
            $response = $this->getSentToMembers(
                campaignId: $campaignId,
                count: $batchSize,
                offset: $offset
            );
            if (!empty($response['sent_to'])) {
                $callback($response['sent_to']);
            }
            $totalItems = $response['total_items'] ?? $batchSize + $offset;
            $offset += $batchSize;
        } while ($totalItems > $offset);
    }

    /**
     * @param string $campaignId
     * @param int|null $loopLimit
     * @return array
     * @throws GuzzleException
     */
    public function getAllSentToMembers(
        string $campaignId,
        ?int $loopLimit = null
    ): array {
        $sentTo = [];
        $loops = 0;

        $this->getAllSentToMembersAndProcess(
            campaignId: $campaignId,
            callback: function ($batch) use (&$sentTo, &$loops, $loopLimit) {
                if (is_null($loopLimit) || $loops < $loopLimit) {
                    $sentTo = [...$sentTo, ...$batch];
                    $loops++;
                }
            },
            batchSize: 1000
        );

        return [
            'total_items' => count($sentTo),
            'sent_to' => $sentTo
        ];
    }

    /**
     * GET /reports/{campaign_id}/unsubscribed
     *
     * @param string $campaignId
     * @param int $count
     * @param int $offset
     * @return array
     * @throws GuzzleException
     */
    public function getUnsubscribedMembers(
        string $campaignId,
        int $count = 1000,
        int $offset = 0
    ): array {
        $response = $this->performRequest(
            method: 'GET',
            endpoint: 'reports/' . $campaignId . '/unsubscribed',
            query: ['count' => $count, 'offset' => $offset],
        );
        return json_decode($response->getBody()->getContents(), true);
    }

    /**
     * @param string $campaignId
     * @param callable $callback
     * @param int $batchSize
     * @return void
     * @throws GuzzleException
     */
    public function getAllUnsubscribedMembersAndProcess(
        string $campaignId,
        callable $callback,
        int $batchSize = 1000
    ): void {
        $offset = 0;

        do {
            $response = $this->getUnsubscribedMembers(
                campaignId: $campaignId,
                count: $batchSize,
                offset: $offset
            );
            if (!empty($response['unsubscribes'])) {
                $callback($response['unsubscribes']);
            }
            $totalItems = $response['total_items'] ?? $batchSize + $offset;
            $offset += $batchSize;
        } while ($totalItems > $offset);
    }

    /**
     * @param string $campaignId
     * @param int|null $loopLimit
     * @return array
     * @throws GuzzleException
     */
    public function getAllUnsubscribedMembers(
        string $campaignId,
        ?int $loopLimit = null
    ): array {
        $unsubscribes = [];
        $loops = 0;

        $this->getAllUnsubscribedMembersAndProcess(
            campaignId: $campaignId,
            callback: function ($batch) use (&$unsubscribes, &$loops, $loopLimit) {
                if (is_null($loopLimit) || $loops < $loopLimit) {
                    $unsubscribes = [...$unsubscribes, ...$batch];
                    $loops++;
                }
            },
            batchSize: 1000
        );

        return [
            'total_items' => count($unsubscribes),
            'unsubscribes' => $unsubscribes
        ];
    }

    // =========================================================================
    // E-COMMERCE STORES, ORDERS & CUSTOMERS (PLAN-03)
    // =========================================================================

    /**
     * GET /ecommerce/stores
     *
     * @param int $count
     * @param int $offset
     * @return array
     * @throws GuzzleException
     */
    public function getEcommerceStores(int $count = 100, int $offset = 0): array
    {
        $query = ['count' => $count, 'offset' => $offset];
        $response = $this->performRequest(method: 'GET', endpoint: 'ecommerce/stores', query: $query);
        return json_decode($response->getBody()->getContents(), true, flags: JSON_THROW_ON_ERROR);
    }

    public function getAllEcommerceStoresAndProcess(callable $callback, int $batchSize = 100, ?callable $shouldContinue = null, ?int $loopLimit = null): void
    {
        $this->streamEcommerceCollection(
            fn (int $offset) => $this->getEcommerceStores($batchSize, $offset),
            'stores', $callback, $batchSize, $shouldContinue, $loopLimit
        );
    }

    public function getAllEcommerceStores(?int $loopLimit = null): array
    {
        $items = [];
        $this->getAllEcommerceStoresAndProcess(
            callback: static function (array $batch) use (&$items): void {
                array_push($items, ...$batch);
            }, loopLimit: $loopLimit
        );
        return ['total_items' => count($items), 'stores' => $items];
    }

    public function getEcommerceOrders(string $storeId, int $count = 1000, int $offset = 0, ?string $customerEmail = null, ?string $campaignId = null): array
    {
        $query = ['count' => $count, 'offset' => $offset];
        if ($customerEmail !== null) $query['customer_email'] = $customerEmail;
        if ($campaignId !== null) $query['campaign_id'] = $campaignId;
        $response = $this->performRequest(method: 'GET', endpoint: 'ecommerce/stores'. '/' . rawurlencode($storeId). '/orders', query: $query);
        return json_decode($response->getBody()->getContents(), true, flags: JSON_THROW_ON_ERROR);
    }

    public function getAllEcommerceOrdersAndProcess(string $storeId, callable $callback, int $batchSize = 1000, ?string $customerEmail = null, ?string $campaignId = null, ?callable $shouldContinue = null, ?int $loopLimit = null): void
    {
        $this->streamEcommerceCollection(
            fn (int $offset) => $this->getEcommerceOrders($storeId, $batchSize, $offset, $customerEmail, $campaignId),
            'orders', $callback, $batchSize, $shouldContinue, $loopLimit
        );
    }

    public function getAllEcommerceOrders(string $storeId, ?string $customerEmail = null, ?string $campaignId = null, ?int $loopLimit = null): array
    {
        $items = [];
        $this->getAllEcommerceOrdersAndProcess(
            storeId: $storeId, callback: static function (array $batch) use (&$items): void {
                array_push($items, ...$batch);
            }, customerEmail: $customerEmail, campaignId: $campaignId, loopLimit: $loopLimit
        );
        return ['total_items' => count($items), 'orders' => $items];
    }

    public function getEcommerceCustomers(string $storeId, int $count = 1000, int $offset = 0): array
    {
        $query = ['count' => $count, 'offset' => $offset];
        $response = $this->performRequest(method: 'GET', endpoint: 'ecommerce/stores'. '/' . rawurlencode($storeId). '/customers', query: $query);
        return json_decode($response->getBody()->getContents(), true, flags: JSON_THROW_ON_ERROR);
    }

    public function getAllEcommerceCustomersAndProcess(string $storeId, callable $callback, int $batchSize = 1000, ?callable $shouldContinue = null, ?int $loopLimit = null): void
    {
        $this->streamEcommerceCollection(
            fn (int $offset) => $this->getEcommerceCustomers($storeId, $batchSize, $offset),
            'customers', $callback, $batchSize, $shouldContinue, $loopLimit
        );
    }

    public function getAllEcommerceCustomers(string $storeId, ?int $loopLimit = null): array
    {
        $items = [];
        $this->getAllEcommerceCustomersAndProcess(
            storeId: $storeId, callback: static function (array $batch) use (&$items): void {
                array_push($items, ...$batch);
            }, loopLimit: $loopLimit
        );
        return ['total_items' => count($items), 'customers' => $items];
    }

    public function getEcommerceProducts(string $storeId, int $count = 1000, int $offset = 0): array
    {
        $query = ['count' => $count, 'offset' => $offset];
        $response = $this->performRequest(method: 'GET', endpoint: 'ecommerce/stores'. '/' . rawurlencode($storeId). '/products', query: $query);
        return json_decode($response->getBody()->getContents(), true, flags: JSON_THROW_ON_ERROR);
    }

    public function getAllEcommerceProductsAndProcess(string $storeId, callable $callback, int $batchSize = 1000, ?callable $shouldContinue = null, ?int $loopLimit = null): void
    {
        $this->streamEcommerceCollection(
            fn (int $offset) => $this->getEcommerceProducts($storeId, $batchSize, $offset),
            'products', $callback, $batchSize, $shouldContinue, $loopLimit
        );
    }

    public function getAllEcommerceProducts(string $storeId, ?int $loopLimit = null): array
    {
        $items = [];
        $this->getAllEcommerceProductsAndProcess(
            storeId: $storeId, callback: static function (array $batch) use (&$items): void {
                array_push($items, ...$batch);
            }, loopLimit: $loopLimit
        );
        return ['total_items' => count($items), 'products' => $items];
    }

    public function getEcommerceCarts(string $storeId, int $count = 1000, int $offset = 0): array
    {
        $query = ['count' => $count, 'offset' => $offset];
        $response = $this->performRequest(method: 'GET', endpoint: 'ecommerce/stores'. '/' . rawurlencode($storeId). '/carts', query: $query);
        return json_decode($response->getBody()->getContents(), true, flags: JSON_THROW_ON_ERROR);
    }

    public function getAllEcommerceCartsAndProcess(string $storeId, callable $callback, int $batchSize = 1000, ?callable $shouldContinue = null, ?int $loopLimit = null): void
    {
        $this->streamEcommerceCollection(
            fn (int $offset) => $this->getEcommerceCarts($storeId, $batchSize, $offset),
            'carts', $callback, $batchSize, $shouldContinue, $loopLimit
        );
    }

    public function getAllEcommerceCarts(string $storeId, ?int $loopLimit = null): array
    {
        $items = [];
        $this->getAllEcommerceCartsAndProcess(
            storeId: $storeId, callback: static function (array $batch) use (&$items): void {
                array_push($items, ...$batch);
            }, loopLimit: $loopLimit
        );
        return ['total_items' => count($items), 'carts' => $items];
    }

    public function getEcommercePromoRules(string $storeId, int $count = 1000, int $offset = 0): array
    {
        $query = ['count' => $count, 'offset' => $offset];
        $response = $this->performRequest(method: 'GET', endpoint: 'ecommerce/stores'. '/' . rawurlencode($storeId). '/promo-rules', query: $query);
        return json_decode($response->getBody()->getContents(), true, flags: JSON_THROW_ON_ERROR);
    }

    public function getAllEcommercePromoRulesAndProcess(string $storeId, callable $callback, int $batchSize = 1000, ?callable $shouldContinue = null, ?int $loopLimit = null): void
    {
        $this->streamEcommerceCollection(
            fn (int $offset) => $this->getEcommercePromoRules($storeId, $batchSize, $offset),
            'promo_rules', $callback, $batchSize, $shouldContinue, $loopLimit
        );
    }

    public function getAllEcommercePromoRules(string $storeId, ?int $loopLimit = null): array
    {
        $items = [];
        $this->getAllEcommercePromoRulesAndProcess(
            storeId: $storeId, callback: static function (array $batch) use (&$items): void {
                array_push($items, ...$batch);
            }, loopLimit: $loopLimit
        );
        return ['total_items' => count($items), 'promo_rules' => $items];
    }

    public function getEcommerceProductVariants(string $storeId, string $productId, int $count = 1000, int $offset = 0): array
    {
        $query = ['count' => $count, 'offset' => $offset];
        $response = $this->performRequest(method: 'GET', endpoint: 'ecommerce/stores'. '/' . rawurlencode($storeId). '/products/' . rawurlencode($productId) . '/variants', query: $query);
        return json_decode($response->getBody()->getContents(), true, flags: JSON_THROW_ON_ERROR);
    }

    public function getAllEcommerceProductVariantsAndProcess(string $storeId, string $productId, callable $callback, int $batchSize = 1000, ?callable $shouldContinue = null, ?int $loopLimit = null): void
    {
        $this->streamEcommerceCollection(
            fn (int $offset) => $this->getEcommerceProductVariants($storeId, $productId, $batchSize, $offset),
            'variants', $callback, $batchSize, $shouldContinue, $loopLimit
        );
    }

    public function getAllEcommerceProductVariants(string $storeId, string $productId, ?int $loopLimit = null): array
    {
        $items = [];
        $this->getAllEcommerceProductVariantsAndProcess(
            storeId: $storeId, productId: $productId, callback: static function (array $batch) use (&$items): void {
                array_push($items, ...$batch);
            }, loopLimit: $loopLimit
        );
        return ['total_items' => count($items), 'variants' => $items];
    }

    public function getEcommercePromoCodes(string $storeId, string $promoRuleId, int $count = 1000, int $offset = 0): array
    {
        $query = ['count' => $count, 'offset' => $offset];
        $response = $this->performRequest(method: 'GET', endpoint: 'ecommerce/stores'. '/' . rawurlencode($storeId). '/promo-rules/' . rawurlencode($promoRuleId) . '/promo-codes', query: $query);
        return json_decode($response->getBody()->getContents(), true, flags: JSON_THROW_ON_ERROR);
    }

    public function getAllEcommercePromoCodesAndProcess(string $storeId, string $promoRuleId, callable $callback, int $batchSize = 1000, ?callable $shouldContinue = null, ?int $loopLimit = null): void
    {
        $this->streamEcommerceCollection(
            fn (int $offset) => $this->getEcommercePromoCodes($storeId, $promoRuleId, $batchSize, $offset),
            'promo_codes', $callback, $batchSize, $shouldContinue, $loopLimit
        );
    }

    public function getAllEcommercePromoCodes(string $storeId, string $promoRuleId, ?int $loopLimit = null): array
    {
        $items = [];
        $this->getAllEcommercePromoCodesAndProcess(
            storeId: $storeId, promoRuleId: $promoRuleId, callback: static function (array $batch) use (&$items): void {
                array_push($items, ...$batch);
            }, loopLimit: $loopLimit
        );
        return ['total_items' => count($items), 'promo_codes' => $items];
    }

    /** Stream bounded pages and fail on repeated source pages rather than looping forever. */
    private function streamEcommerceCollection(callable $fetch, string $key, callable $callback, int $batchSize, ?callable $shouldContinue, ?int $loopLimit): void
    {
        if ($batchSize < 1 || $batchSize > 1000 || ($loopLimit !== null && $loopLimit < 0)) {
            throw new \InvalidArgumentException('Invalid ecommerce pagination bounds.');
        }
        $offset = 0;
        $loops = 0;
        $seen = [];
        while ($loopLimit === null || $loops < $loopLimit) {
            if ($shouldContinue && !$shouldContinue()) {
                throw new \RuntimeException('Ecommerce synchronization cancelled.');
            }
            $response = $fetch($offset);
            if (!isset($response[$key]) || !is_array($response[$key])) {
                throw new \UnexpectedValueException('Malformed ecommerce collection response.');
            }
            $batch = $response[$key];
            if ($batch === []) return;
            $fingerprint = hash('sha256', json_encode(array_column($batch, 'id'), JSON_THROW_ON_ERROR));
            if (isset($seen[$fingerprint])) {
                throw new \RuntimeException('Ecommerce pagination repeated a source page.');
            }
            $seen[$fingerprint] = true;
            if ($callback($batch) === false) return;
            $offset += $batchSize;
            $loops++;
            if (isset($response['total_items']) ? $offset >= (int)$response['total_items'] : count($batch) < $batchSize) return;
        }
    }

    // =========================================================================
    // ORGANIZATIONAL TAXONOMY: FOLDERS & TEMPLATES (PLAN-03)
    // =========================================================================

    /**
     * GET /campaign-folders
     *
     * @param int $count
     * @param int $offset
     * @return array
     * @throws GuzzleException
     */
    public function getCampaignFolders(int $count = 100, int $offset = 0): array
    {
        $response = $this->performRequest(
            method: 'GET',
            endpoint: 'campaign-folders',
            query: ['count' => $count, 'offset' => $offset],
        );
        return json_decode($response->getBody()->getContents(), true);
    }

    /**
     * @param callable $callback
     * @param int $batchSize
     * @return void
     * @throws GuzzleException
     */
    public function getAllCampaignFoldersAndProcess(
        callable $callback,
        int $batchSize = 100
    ): void {
        $offset = 0;

        do {
            $response = $this->getCampaignFolders(
                count: $batchSize,
                offset: $offset
            );
            if (!empty($response['folders'])) {
                $callback($response['folders']);
            }
            $totalItems = $response['total_items'] ?? $batchSize + $offset;
            $offset += $batchSize;
        } while ($totalItems > $offset);
    }

    /**
     * @param int|null $loopLimit
     * @return array
     * @throws GuzzleException
     */
    public function getAllCampaignFolders(?int $loopLimit = null): array
    {
        $folders = [];
        $loops = 0;

        $this->getAllCampaignFoldersAndProcess(
            callback: function ($batch) use (&$folders, &$loops, $loopLimit) {
                if (is_null($loopLimit) || $loops < $loopLimit) {
                    $folders = [...$folders, ...$batch];
                    $loops++;
                }
            },
            batchSize: 100
        );

        return [
            'total_items' => count($folders),
            'folders' => $folders
        ];
    }

    /**
     * GET /templates
     *
     * @param int $count
     * @param int $offset
     * @param string $type
     * @return array
     * @throws GuzzleException
     */
    public function getTemplates(
        int $count = 1000,
        int $offset = 0,
        string $type = 'user'
    ): array {
        $response = $this->performRequest(
            method: 'GET',
            endpoint: 'templates',
            query: ['count' => $count, 'offset' => $offset, 'type' => $type],
        );
        return json_decode($response->getBody()->getContents(), true);
    }

    /**
     * @param callable $callback
     * @param string $type
     * @param int $batchSize
     * @return void
     * @throws GuzzleException
     */
    public function getAllTemplatesAndProcess(
        callable $callback,
        string $type = 'user',
        int $batchSize = 1000
    ): void {
        $offset = 0;

        do {
            $response = $this->getTemplates(
                count: $batchSize,
                offset: $offset,
                type: $type
            );
            if (!empty($response['templates'])) {
                $callback($response['templates']);
            }
            $totalItems = $response['total_items'] ?? $batchSize + $offset;
            $offset += $batchSize;
        } while ($totalItems > $offset);
    }

    /**
     * @param string $type
     * @param int|null $loopLimit
     * @return array
     * @throws GuzzleException
     */
    public function getAllTemplates(string $type = 'user', ?int $loopLimit = null): array
    {
        $templates = [];
        $loops = 0;

        $this->getAllTemplatesAndProcess(
            callback: function ($batch) use (&$templates, &$loops, $loopLimit) {
                if (is_null($loopLimit) || $loops < $loopLimit) {
                    $templates = [...$templates, ...$batch];
                    $loops++;
                }
            },
            type: $type,
            batchSize: 1000
        );

        return [
            'total_items' => count($templates),
            'templates' => $templates
        ];
    }

    // =========================================================================
    // AUTOMATIONS (CUSTOMER JOURNEYS & CLASSIC AUTOMATIONS)
    // =========================================================================

    /**
     * GET /automations
     *
     * @param int $count
     * @param int $offset
     * @param string|null $status
     * @return array
     * @throws GuzzleException
     */
    public function getAutomations(
        int $count = 1000,
        int $offset = 0,
        ?string $status = null,
    ): array {
        $query = [
            "count" => $count,
            "offset" => $offset,
        ];
        if ($status) {
            $query['status'] = $status;
        }
        $response = $this->performRequest(
            method: "GET",
            endpoint: "automations",
            query: $query,
        );
        return json_decode($response->getBody()->getContents(), true);
    }

    /**
     * @param callable $callback
     * @param string|null $status
     * @param int $batchSize
     * @return void
     * @throws GuzzleException
     */
    public function getAllAutomationsAndProcess(
        callable $callback,
        ?string $status = null,
        int $batchSize = 1000,
    ): void {
        $offset = 0;

        do {
            $response = $this->getAutomations(
                count: $batchSize,
                offset: $offset,
                status: $status,
            );
            if (!empty($response['automations'])) {
                $callback($response['automations']);
            }
            $totalItems = $response['total_items'] ?? $batchSize + $offset;
            $offset += $batchSize;
        } while ($totalItems > $offset);
    }

    /**
     * @param string|null $status
     * @param int|null $loopLimit
     * @return array
     * @throws GuzzleException
     */
    public function getAllAutomations(
        ?string $status = null,
        ?int $loopLimit = null,
    ): array {
        $automations = [];
        $loops = 0;

        $this->getAllAutomationsAndProcess(
            callback: function ($batch) use (&$automations, &$loops, $loopLimit) {
                if (is_null($loopLimit) || $loops < $loopLimit) {
                    $automations = [...$automations, ...$batch];
                    $loops++;
                }
            },
            status: $status,
            batchSize: 1000,
        );

        return [
            'total_items' => count($automations),
            'automations' => $automations,
        ];
    }

    /**
     * GET /automations/{workflow_id}/emails
     *
     * @param string $workflowId
     * @return array
     * @throws GuzzleException
     */
    public function getAutomationEmails(string $workflowId): array
    {
        $response = $this->performRequest(
            method: "GET",
            endpoint: "automations/" . $workflowId . "/emails",
        );
        return json_decode($response->getBody()->getContents(), true);
    }
}
