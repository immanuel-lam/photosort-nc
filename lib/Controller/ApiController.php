<?php

declare(strict_types=1);

namespace OCA\PhotoSort\Controller;

use OCA\PhotoSort\AppInfo\Application;
use OCA\PhotoSort\Db\SortJobMapper;
use OCA\PhotoSort\Service\SortService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IRequest;

class ApiController extends Controller {
    public function __construct(
        IRequest $request,
        private SortService $service,
        private SortJobMapper $mapper,
        private IRootFolder $rootFolder,
        private ?string $userId,
    ) {
        parent::__construct(Application::APP_ID, $request);
    }

    #[NoAdminRequired]
    public function enqueue(): JSONResponse {
        if ($this->userId === null) {
            return new JSONResponse(['error' => 'Not logged in'], Http::STATUS_UNAUTHORIZED);
        }
        $source = trim((string)$this->request->getParam('source', ''));
        $destination = trim((string)$this->request->getParam('destination', ''));
        if ($source === '' || $destination === '') {
            return new JSONResponse(['error' => 'Source and destination are required'], Http::STATUS_BAD_REQUEST);
        }

        $opts = [
            'dateFormat' => (string)$this->request->getParam('dateFormat', '%Y/%Y-%m/%Y-%m-%d'),
            'priority' => (string)$this->request->getParam('priority', 'exif,filename,created,modified'),
            'proximityWindow' => (int)$this->request->getParam('proximityWindow', 30),
            'dateFirst' => filter_var($this->request->getParam('dateFirst', false), FILTER_VALIDATE_BOOL),
            'workers' => (int)$this->request->getParam('workers', 4),
            'dryRun' => filter_var($this->request->getParam('dryRun', true), FILTER_VALIDATE_BOOL),
        ];

        try {
            $job = $this->service->enqueue($this->userId, $source, $destination, $opts);
        } catch (\Throwable $e) {
            return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
        }
        return new JSONResponse(['job' => $job]);
    }

    #[NoAdminRequired]
    public function getJobs(): JSONResponse {
        if ($this->userId === null) {
            return new JSONResponse(['jobs' => []]);
        }
        return new JSONResponse(['jobs' => $this->mapper->findAllForUser($this->userId)]);
    }

    #[NoAdminRequired]
    public function getJob(int $id): JSONResponse {
        try {
            return new JSONResponse($this->mapper->findForUser($id, (string)$this->userId));
        } catch (DoesNotExistException) {
            return new JSONResponse(['error' => 'Not found'], Http::STATUS_NOT_FOUND);
        }
    }

    #[NoAdminRequired]
    public function cancel(int $id): JSONResponse {
        $this->service->cancel($id, (string)$this->userId);
        return new JSONResponse(['ok' => true]);
    }

    #[NoAdminRequired]
    public function clearDone(): JSONResponse {
        $n = $this->mapper->deleteFinishedForUser((string)$this->userId);
        return new JSONResponse(['cleared' => $n]);
    }

    /**
     * List sub-folders of a given path in the user's files, for the folder picker
     * fallback. (The frontend primarily uses OC.dialogs.filePicker, but this lets
     * tests and headless clients browse too.)
     */
    #[NoAdminRequired]
    public function browse(): JSONResponse {
        if ($this->userId === null) {
            return new JSONResponse(['error' => 'Not logged in'], Http::STATUS_UNAUTHORIZED);
        }
        $path = trim((string)$this->request->getParam('path', '/'));
        $userFolder = $this->rootFolder->getUserFolder($this->userId);
        $node = $path === '' || $path === '/' ? $userFolder : null;
        if ($node === null) {
            if (!$userFolder->nodeExists($path)) {
                return new JSONResponse(['error' => 'Not found'], Http::STATUS_NOT_FOUND);
            }
            $node = $userFolder->get($path);
        }
        if (!$node instanceof Folder) {
            return new JSONResponse(['error' => 'Not a folder'], Http::STATUS_BAD_REQUEST);
        }
        $folders = [];
        foreach ($node->getDirectoryListing() as $child) {
            if ($child instanceof Folder) {
                $folders[] = [
                    'name' => $child->getName(),
                    'path' => '/' . ltrim($userFolder->getRelativePath($child->getPath()) ?? '', '/'),
                ];
            }
        }
        usort($folders, static fn ($a, $b) => strcasecmp($a['name'], $b['name']));
        return new JSONResponse(['path' => $path, 'folders' => $folders]);
    }
}
