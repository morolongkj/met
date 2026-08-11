<?php
namespace App\Controllers;

use CodeIgniter\Config\Services;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\RESTful\ResourceController;

class NotificationsController extends ResourceController
{
    protected $modelName = 'App\Models\NotificationModel';
    protected $format    = 'json';
    private const CAP_FEED_URL = 'https://share.csis.gov.ls/api/cap/rss.xml';
    private const CAP_ALLOWED_HOST = 'share.csis.gov.ls';

    public function __construct()
    {

    }

    public function rss()
    {
        return $this->proxyXml(self::CAP_FEED_URL);
    }

    public function cap()
    {
        $url = trim((string) $this->request->getGet('url'));

        if ($url === '') {
            return $this->failValidationErrors('Missing required parameter: url');
        }

        if (! $this->isAllowedCapUrl($url)) {
            return $this->failForbidden('Unsupported CAP URL.');
        }

        return $this->proxyXml($url);
    }

    /**
     * Return an array of resource objects, themselves in array format.
     *
     * @return ResponseInterface
     */
    public function index($id = null)
    {
        if ($id !== null) {
            $notification = $this->model->find($id);
            if (! $notification) {
                return $this->failNotFound('Notification not found');
            }

            return $this->respond($notification, 200);
        }

        $perPage   = $this->request->getGet('perPage') ?? 'all';
        $page      = $this->request->getGet('page') ?? 1;
        $filters   = $this->request->getGet();
        $sortField = $this->request->getGet('sortField') ?? 'created_at';
        $sortOrder = $this->request->getGet('sortOrder') ?? 'desc';

        $builder = $this->model;

        // Apply filter for description using LIKE
        if (! empty($filters['description'])) {
            $builder = $builder->like('description', $filters['description']);
        }

        $builder = $builder->orderBy($sortField, $sortOrder);

        if ($perPage === 'all') {
            // Fetch all notifications without pagination
            $notifications      = $builder->get()->getResultArray();
            $totalNotifications = count($notifications);
        } else {
                                                                    // Fetch paginated notifications
            $totalNotifications = $builder->countAllResults(false); // Count without applying limits
            $notifications      = $builder->limit((int) $perPage, ((int) $page - 1) * (int) $perPage)->get()->getResultArray();
        }

        $data = [
            'status' => true,
            'data'   => [
                'notifications' => $notifications,
                'pagination'    => $perPage === 'all' ? null : [
                    'currentPage'        => $page,
                    'perPage'            => $perPage,
                    'totalPages'         => ceil($totalNotifications / $perPage),
                    'totalNotifications' => $totalNotifications,
                ],
            ],
        ];

        return $this->respond($data, 200);
    }

    /**
     * Return the properties of a resource object.
     *
     * @param int|string|null $id
     *
     * @return ResponseInterface
     */
    public function show($id = null)
    {
        //
    }

    /**
     * Return a new resource object, with default properties.
     *
     * @return ResponseInterface
     */
    public function new ()
    {
        //
    }

    /**
     * Create a new resource object, from "posted" parameters.
     *
     * @return ResponseInterface
     */
    public function create()
    {
        //
    }

    /**
     * Return the editable properties of a resource object.
     *
     * @param int|string|null $id
     *
     * @return ResponseInterface
     */
    public function edit($id = null)
    {
        //
    }

    /**
     * Add or update a model resource, from "posted" properties.
     *
     * @param int|string|null $id
     *
     * @return ResponseInterface
     */
    public function update($id = null)
    {
        //
    }

    /**
     * Delete the designated resource object from the model.
     *
     * @param int|string|null $id
     *
     * @return ResponseInterface
     */
    public function delete($id = null)
    {
        //
    }

    private function proxyXml(string $url)
    {
        try {
            $client = Services::curlrequest([
                'timeout' => 15,
                'connect_timeout' => 10,
                'verify' => true,
                'http_errors' => false,
                'headers' => [
                    'Accept' => 'application/xml,text/xml;q=0.9,*/*;q=0.8',
                ],
            ]);

            $response = $client->get($url);
            $status   = $response->getStatusCode();
            $body     = (string) $response->getBody();

            if ($status >= 400 || trim($body) === '') {
                return $this->failServerError('Unable to fetch remote CAP resource.');
            }

            return $this->response
                ->setStatusCode(200)
                ->setHeader('Content-Type', 'application/xml; charset=utf-8')
                ->setBody($body);
        } catch (\Throwable $e) {
            log_message('error', 'CAP proxy request failed: {message}', [
                'message' => $e->getMessage(),
            ]);

            return $this->failServerError('Unable to fetch remote CAP resource.');
        }
    }

    private function isAllowedCapUrl(string $url): bool
    {
        $parts = parse_url($url);

        if (! is_array($parts)) {
            return false;
        }

        $host   = $parts['host'] ?? '';
        $scheme = $parts['scheme'] ?? '';
        $path   = $parts['path'] ?? '';

        return $scheme === 'https'
            && $host === self::CAP_ALLOWED_HOST
            && str_starts_with($path, '/api/cap/');
    }
}
