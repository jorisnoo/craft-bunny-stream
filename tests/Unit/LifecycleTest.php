<?php

use craft\base\Element;
use craft\config\GeneralConfig;
use craft\console\Application;
use craft\db\Command;
use craft\db\Connection;
use craft\elements\Asset;
use craft\elements\db\AssetQuery;
use craft\events\ModelEvent;
use craft\events\ReplaceAssetEvent;
use craft\fieldlayoutelements\CustomField;
use craft\models\FieldLayout;
use craft\queue\Queue;
use craft\services\Assets;
use craft\services\Config;
use craft\services\Elements;
use craft\services\Fields;
use Noo\CraftBunnyStream\BunnyStream;
use Noo\CraftBunnyStream\fields\BunnyStreamField;
use Noo\CraftBunnyStream\helpers\BunnyStreamApiHelper;
use Noo\CraftBunnyStream\helpers\BunnyStreamHelper;
use Noo\CraftBunnyStream\jobs\CreateBunnyStreamVideoJob;
use Noo\CraftBunnyStream\jobs\DeleteBunnyStreamVideoJob;
use Noo\CraftBunnyStream\jobs\RefreshBunnyStreamMetadataJob;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Process;
use ToshY\BunnyNet\BunnyHttpClient;
use ToshY\BunnyNet\Model\Api\Stream\ManageVideos\DeleteVideo;
use ToshY\BunnyNet\Model\Client\BunnyHttpClientResponseInterface;
use yii\base\Event;
use yii\db\Transaction;
use yii\mutex\Mutex;

beforeEach(function () {
    $this->oldApp = Craft::$app;
    $this->oldHandlers = (new ReflectionProperty(Event::class, '_events'))->getValue();
    $this->app = $this->createStub(Application::class);
    Craft::$app = $this->app;
    $general = new GeneralConfig();
    $general->securityKey = 'local-test-key';
    $config = $this->createStub(Config::class);
    $config->method('getGeneral')->willReturn($general);
    $this->app->method('getConfig')->willReturn($config);

    $plugin = (new ReflectionClass(BunnyStream::class))->newInstanceWithoutConstructor();
    BunnyStream::setInstance($plugin);
    $plugin->setSettings(['bunnyStreamLibraryId' => '41']);
    (new ReflectionMethod(BunnyStream::class, 'attachEventHandlers'))->invoke($plugin);

    $this->active = true;
    $transaction = $this->createStub(Transaction::class);
    $this->db = $this->getMockBuilder(Connection::class)->onlyMethods(['getTransaction', 'transaction', 'createCommand'])->disableOriginalConstructor()->getMock();
    $this->db->method('getTransaction')->willReturnCallback(fn() => $this->active ? $transaction : null);
    $this->db->method('transaction')->willReturnCallback(fn($save) => $save($this->db));
    $this->command = $this->createStub(Command::class);
    $this->db->method('createCommand')->willReturn($this->command);
    $this->app->method('getDb')->willReturn($this->db);
    $this->jobs = [];
    $queue = $this->getMockBuilder(Queue::class)->onlyMethods(['push'])->disableOriginalConstructor()->getMock();
    $queue->method('push')->willReturnCallback(function ($job) {
        $this->jobs[] = $job;
        return (string)count($this->jobs);
    });
    $this->app->method('getQueue')->willReturn($queue);

    $this->field = new BunnyStreamField(['handle' => 'volumeStream']);
    $this->layout = $this->createStub(FieldLayout::class);
    $this->layout->method('getCustomFields')->willReturnCallback(fn() => [$this->field]);
    $this->layout->method('getFieldByHandle')->willReturn($this->field);
    $fields = $this->createStub(Fields::class);
    $fields->method('getLayoutsByType')->willReturn([$this->layout]);
    $this->app->method('getFields')->willReturn($fields);
    $this->rows = [];
    $query = $this->createStub(AssetQuery::class);
    foreach (['id', 'site', 'status', 'trashed', 'drafts', 'revisions', 'provisionalDrafts'] as $method) {
        $query->method($method)->willReturnSelf();
    }
    $query->method('all')->willReturnCallback(fn() => $this->rows);
    $this->elements = $this->createMock(Elements::class);
    $this->elements->method('createElementQuery')->willReturn($query);
    $this->app->method('getElements')->willReturn($this->elements);
    $this->guid = '3b9c54d0-1e19-46c1-b84d-64ca55b8438f';

    $this->asset = function (?array $attributes = null, bool $withField = true) {
        $asset = $this->getMockBuilder(Asset::class)->disableOriginalConstructor()
            ->onlyMethods(['getFieldLayout', 'getFieldValue', 'setFieldValue', 'setFocalPoint', 'getUrl'])->getMock();
        $asset->id = 27;
        $asset->uid = 'e5df6e35-c769-4398-8236-96fb47ac3fad';
        $asset->siteId = 3;
        $asset->kind = Asset::KIND_VIDEO;
        $asset->method('getFieldLayout')->willReturn($withField ? $this->layout : null);
        $asset->method('getUrl')->willReturn('https://assets.example.test/video.mp4');
        $value = $this->field->normalizeValue($attributes, $asset);
        $asset->method('getFieldValue')->willReturnCallback(static function () use (&$value) { return $value; });
        $asset->method('setFieldValue')->willReturnCallback(function ($handle, $attributes) use ($asset, &$value) {
            $value = $this->field->normalizeValue($attributes, $asset);
        });
        return $asset;
    };
    $this->owned = function () {
        $asset = ($this->asset)();
        $receipt = DeleteBunnyStreamVideoJob::forCreatedVideo($asset, $this->guid);
        $asset->setFieldValue('volumeStream', ['videoId' => $this->guid, 'ownershipProof' => $receipt->ownershipProof]);
        return $asset;
    };
    $this->finish = function (bool $commit) {
        $this->active = false;
        $this->db->trigger($commit ? Connection::EVENT_COMMIT_TRANSACTION : Connection::EVENT_ROLLBACK_TRANSACTION);
    };
});

afterEach(function () {
    (new ReflectionProperty(Event::class, '_events'))->setValue(null, $this->oldHandlers);
    (new ReflectionProperty(BunnyStreamApiHelper::class, 'client'))->setValue(null, null);
    Craft::$app = $this->oldApp;
});

it('queues release of the persisted old link and creation only for a successful replacement transaction', function (bool $commit) {
    $this->elements->expects($this->never())->method('saveElement');
    $this->rows = [($this->owned)()];
    $asset = ($this->asset)(['videoId' => 'babf2321-5d62-41ea-9bac-6fcd7cede149']);
    $asset->expects($this->once())->method('setFocalPoint')->with(null);
    Event::trigger(Assets::class, Assets::EVENT_BEFORE_REPLACE_ASSET, new ReplaceAssetEvent(['asset' => $asset]));
    expect(BunnyStreamHelper::getBunnyStreamVideoId($asset))->toBeNull()
        ->and(BunnyStreamHelper::getBunnyStreamFieldAttributes($asset)->generation)->not->toBeEmpty()
        ->and($asset->resaving)->toBeFalse();
    $asset->setScenario(Asset::SCENARIO_REPLACE);
    Event::trigger($asset, Element::EVENT_AFTER_PROPAGATE, new ModelEvent());
    expect($this->jobs)->toBeEmpty();
    ($this->finish)($commit);
    if ($commit) {
        expect($this->jobs)->toHaveCount(2)
            ->and($this->jobs[0])->toBeInstanceOf(DeleteBunnyStreamVideoJob::class)
            ->and($this->jobs[0]->videoId)->toBe($this->guid)
            ->and($this->jobs[1])->toBeInstanceOf(CreateBunnyStreamVideoJob::class)
            ->and($this->jobs[1]->siteId)->toBe(3);
    } else {
        $this->db->trigger(Connection::EVENT_COMMIT_TRANSACTION);
        expect($this->jobs)->toBeEmpty();
    }
})->with(['commit' => true, 'rollback followed by unrelated commit' => false]);

it('never saves a deleted asset and preserves restorable streams', function (bool $hard, bool $keepFile, bool $shouldQueue) {
    $this->elements->expects($this->never())->method('saveElement');
    $this->rows = [($this->owned)()];
    $asset = ($this->asset)(); // The event sender need not even have the original field value.
    $asset->hardDelete = $hard;
    $asset->keepFileOnDelete = $keepFile;
    Event::trigger($asset, Element::EVENT_BEFORE_DELETE);
    $this->rows = [];
    Event::trigger($asset, Element::EVENT_AFTER_DELETE);
    expect($this->jobs)->toBeEmpty();
    ($this->finish)(true);
    expect($this->jobs)->toHaveCount($shouldQueue ? 1 : 0);
    if ($shouldQueue) {
        expect($this->jobs[0]->videoId)->toBe($this->guid);
    }
})->with([
    'hard delete' => [true, false, true],
    'soft delete without recoverable file' => [false, false, true],
    'soft delete with recoverable file' => [false, true, false],
]);

it('restarts creation after restoring an asset whose upload was skipped while trashed', function () {
    $asset = ($this->asset)();
    Event::trigger($asset, Element::EVENT_AFTER_RESTORE);
    ($this->finish)(true);
    expect($this->jobs)->toHaveCount(1)->and($this->jobs[0]->assetId)->toBe($asset->id);
});

it('skips both queueing and CLI bootstrap on volumes without the field', function () {
    $asset = ($this->asset)(null, false);
    Event::trigger($asset, Element::EVENT_AFTER_PROPAGATE, new ModelEvent());
    expect(BunnyStreamHelper::updateOrCreateBunnyStreamAsset($asset))->toBeFalse()
        ->and(BunnyStreamHelper::getThumbnailUrl($asset))->toBeNull();
    ($this->finish)(true);
    expect($this->jobs)->toBeEmpty();
});

it('rechecks the asset inside the shared creator mutex before either CLI or queue creates a video', function (bool $queued) {
    $stale = ($this->asset)();
    $mutex = $this->createMock(Mutex::class);
    $mutex->expects($this->once())->method('acquire')->with('bunny-stream:asset:27', 5)->willReturn(true);
    $mutex->expects($this->once())->method('release')->with('bunny-stream:asset:27');
    $this->app->method('getMutex')->willReturn($mutex);
    $current = ($this->owned)();
    if ($queued) {
        $this->elements->expects($this->exactly(2))->method('getElementById')->willReturnOnConsecutiveCalls($stale, $current);
        (new CreateBunnyStreamVideoJob(['assetId' => 27, 'siteId' => 3]))->execute(null);
    } else {
        $this->elements->expects($this->once())->method('getElementById')->willReturn($current);
        expect(BunnyStreamHelper::updateOrCreateBunnyStreamAsset($stale))->toBeFalse();
    }
    expect($this->jobs)->toBeEmpty();
})->with(['queue' => true, 'CLI' => false]);

it('restores save flags even when Craft fails to persist stream data', function () {
    $asset = ($this->asset)();
    $asset->setScenario(Asset::SCENARIO_REPLACE);
    $this->elements->method('saveElement')->willThrowException(new RuntimeException('save failed'));
    expect(fn() => BunnyStreamHelper::saveBunnyStreamAttributesToAsset($asset, null))->toThrow(RuntimeException::class)
        ->and($asset->getScenario())->toBe(Asset::SCENARIO_REPLACE)
        ->and($asset->resaving)->toBeFalse();
});

it('deletes only an attested unreferenced GUID in its original library', function (string $case) {
    $owner = ($this->owned)();
    $candidate = DeleteBunnyStreamVideoJob::forPersistedLink($owner);
    $existing = ($this->asset)(['videoId' => $this->guid]);
    expect(DeleteBunnyStreamVideoJob::forPersistedLink($existing))->toBeNull();
    switch ($case) {
        case 'survivor':
            $this->rows = [$existing];
            break;
        case 'restorable survivor':
            $existing->dateDeleted = new DateTime();
            $existing->keptFile = true;
            $this->rows = [$existing];
            break;
        case 'other asset':
            $candidate->assetUid = 'a83052c8-91d6-48c0-a58c-2314d2bd9ffe';
            break;
        case 'other video':
            $candidate->videoId = '910a2796-a659-4bd4-8e56-beddab410c63';
            break;
        case 'other library':
            BunnyStream::getInstance()->getSettings()->bunnyStreamLibraryId = '42';
            break;
    }
    $http = $this->createMock(BunnyHttpClient::class);
    if ($case === 'orphan') {
        $http->expects($this->once())->method('request')->with($this->callback(
            fn($request) => $request instanceof DeleteVideo && $request->videoId === $this->guid && $request->libraryId === 41
        ))->willReturn($this->createStub(BunnyHttpClientResponseInterface::class));
    } else {
        $http->expects($this->never())->method('request');
    }
    (new ReflectionProperty(BunnyStreamApiHelper::class, 'client'))->setValue(null, $http);
    $candidate->execute(null);
})->with(['orphan', 'survivor', 'restorable survivor', 'other asset', 'other video', 'other library']);

it('publishes the created GUID only if the same asset generation still exists after Bunny responds', function (string $outcome) {
    $this->active = false;
    $this->app->env = 'production';
    $mutex = $this->createMock(Mutex::class);
    $mutex->expects($this->once())->method('acquire')->willReturn(true);
    $mutex->expects($this->once())->method('release');
    $this->app->method('getMutex')->willReturn($mutex);
    $source = ($this->asset)(['generation' => 'before']);
    $latest = match ($outcome) {
        'deleted' => null,
        'replaced' => ($this->asset)(['generation' => 'after']),
        default => ($this->asset)(['generation' => 'before']),
    };
    $this->elements->method('getElementById')->willReturnOnConsecutiveCalls($source, $latest);
    $shouldSave = in_array($outcome, ['success', 'save fails'], true);
    $this->elements->expects($shouldSave ? $this->once() : $this->never())->method('saveElement')->willReturn($outcome === 'success');

    $fetched = $this->createStub(BunnyHttpClientResponseInterface::class);
    $fetched->method('getContents')->willReturn(['statusCode' => 200, 'id' => $this->guid]);
    $metadata = $this->createStub(BunnyHttpClientResponseInterface::class);
    $metadata->method('getContents')->willReturn(['guid' => $this->guid, 'status' => 1]);
    $http = $this->createMock(BunnyHttpClient::class);
    $http->expects($this->exactly(2))->method('request')->willReturnOnConsecutiveCalls($fetched, $metadata);
    (new ReflectionProperty(BunnyStreamApiHelper::class, 'client'))->setValue(null, $http);

    if ($outcome === 'save fails') {
        expect(fn() => BunnyStreamHelper::updateOrCreateBunnyStreamAsset($source))->toThrow(\Noo\CraftBunnyStream\exceptions\BunnyException::class);
    } else {
        expect(BunnyStreamHelper::updateOrCreateBunnyStreamAsset($source))->toBe($outcome === 'success');
    }
    expect($this->jobs)->toHaveCount(1);
    if ($outcome === 'success') {
        expect(DeleteBunnyStreamVideoJob::forPersistedLink($latest)?->videoId)->toBe($this->guid)
            ->and($this->jobs[0])->toBeInstanceOf(RefreshBunnyStreamMetadataJob::class)
            ->and($this->jobs[0]->videoId)->toBe($this->guid);
    } else {
        expect($this->jobs[0])->toBeInstanceOf(DeleteBunnyStreamVideoJob::class)
            ->and($this->jobs[0]->videoId)->toBe($this->guid);
    }
})->with(['success', 'deleted', 'replaced', 'save fails']);

it('bounds worker retries and reserves longer than a binary upload', function () {
    $create = new CreateBunnyStreamVideoJob();
    expect($create->getTtr())->toBeGreaterThan(3600);
    expect($create->canRetry(1, new RuntimeException()))->toBeFalse();
    $job = new DeleteBunnyStreamVideoJob();
    expect($job->canRetry(1, new RuntimeException()))->toBeTrue()
        ->and($job->canRetry(3, new RuntimeException()))->toBeFalse()
        ->and($job->canRetry(1, new \Noo\CraftBunnyStream\exceptions\MissingConfigurationException()))->toBeFalse();
});

it('lets the queue rerun a creation whose worker process was killed, up to three attempts', function (string $exception) {
    $job = new CreateBunnyStreamVideoJob();
    $error = new $exception($this->createStub(Process::class));
    expect($job->canRetry(1, $error))->toBeTrue()
        ->and($job->canRetry(2, $error))->toBeTrue()
        ->and($job->canRetry(3, $error))->toBeFalse();
})->with(['restarted' => ProcessSignaledException::class, 'crashed' => ProcessFailedException::class]);

it('retries after a busy replacement and stops if the asset has since been deleted or linked', function (bool $deleted) {
    $mutex = $this->createMock(Mutex::class);
    $mutex->expects($this->once())->method('acquire')->willReturn(false);
    $this->app->method('getMutex')->willReturn($mutex);
    $this->elements->method('getElementById')->willReturnOnConsecutiveCalls(
        ($this->asset)(['generation' => 'replacement']), $deleted ? null : ($this->owned)()
    );
    (new CreateBunnyStreamVideoJob(['assetId' => 27, 'siteId' => 3]))->execute(null);
    expect($this->jobs)->toHaveCount(1);
    $this->jobs[0]->execute(null);
    expect($this->jobs)->toHaveCount(1);
})->with(['deleted' => true, 'linked' => false]);

it('keeps API attempts available during a long upload but bounds lock waits', function () {
    $mutex = $this->createStub(Mutex::class);
    $mutex->method('acquire')->willReturn(false);
    $this->app->method('getMutex')->willReturn($mutex);
    $this->elements->method('getElementById')->willReturn(($this->asset)());
    $job = new CreateBunnyStreamVideoJob(['assetId' => 27, 'attempt' => 2]);
    foreach ([15, 45, 105] as $wait) {
        $job->execute(null);
        $job = array_pop($this->jobs);
        expect([$job->busyWait, $job->attempt])->toBe([$wait, 2]);
    }
    $job->busyWait = $job->getTtr();
    expect(fn() => $job->execute(null))->toThrow(\Noo\CraftBunnyStream\exceptions\AssetBusyException::class)
        ->and($this->jobs)->toBeEmpty();
});

it('persists the current link under the destination slot before deciding whether to upload', function (string $handle, string $state) {
    $source = '4894f062-3cde-452e-b4b8-4cd4736d3fe4';
    $destination = '158daa9f-f94f-4eef-8348-97fa73191472';
    $this->field->layoutElement = $this->createStub(CustomField::class);
    $this->field->layoutElement->uid = $source;
    $proof = DeleteBunnyStreamVideoJob::forCreatedVideo(($this->asset)(), $this->guid)->ownershipProof;
    $link = [
        'videoId' => $state === 'replaced' ? null : $this->guid,
        'metaData' => $state === 'replaced' ? null : ['status' => 4, 'thumbnailFileName' => 'frame.jpg'],
        'ownershipProof' => $state === 'owned' ? $proof : null,
        'generation' => $state === 'legacy' ? null : 'current-file',
    ];
    $stored = $this->field->serializeValue($this->field->normalizeValue($link, null), null);
    $this->command->method('queryScalar')->willReturn(json_encode([$source => $stored]));

    // The editor loaded this asset before the last replacement or metadata save.
    $asset = ($this->asset)(['videoId' => 'babf2321-5d62-41ea-9bac-6fcd7cede149']);
    $asset->siteSettingsId = 11;
    $asset->newLocation = '{folder:2}moved.mp4';
    Event::trigger($asset, Element::EVENT_BEFORE_SAVE, new ModelEvent());

    $this->field = new BunnyStreamField(['handle' => $handle]);
    $this->field->layoutElement = $this->createStub(CustomField::class);
    $this->field->layoutElement->uid = $destination;
    $asset->newLocation = null;
    $current = ($this->asset)();
    $current->expects($this->once())->method('setFieldValue')->with($handle, $link);
    $this->elements->expects($this->once())->method('getElementById')->with(27, Asset::class, 3)->willReturn($current);
    $content = [];
    $this->elements->expects($this->once())->method('saveElement')->willReturnCallback(function ($saving) use (&$content) {
        expect($saving->resaving)->toBeTrue();
        $field = BunnyStreamHelper::getBunnyStreamFieldForAsset($saving);
        $content[$field->layoutElement->uid] = $field->serializeValue($saving->getFieldValue($field->handle), $saving);
        Event::trigger($saving, Element::EVENT_AFTER_PROPAGATE, new ModelEvent());
        return true;
    });
    Event::trigger($asset, Element::EVENT_AFTER_PROPAGATE, new ModelEvent());
    expect($content)->toBe([$destination => $stored])
        ->and(BunnyStreamHelper::getBunnyStreamFieldAttributes($asset)->toArray())->toBe($link)
        ->and($this->jobs)->toBeEmpty();

    $reloaded = ($this->asset)($content[$destination]);
    if ($state !== 'replaced') {
        Event::trigger($reloaded, Element::EVENT_AFTER_PROPAGATE, new ModelEvent());
        expect(BunnyStreamHelper::getRelativeThumbnailUrl($reloaded))->toBe("/$this->guid/frame.jpg")
            ->and(BunnyStreamHelper::getEmbedUrl($reloaded))->toContain($this->guid);
        $this->rows = [$reloaded];
        $reloaded->hardDelete = true;
        Event::trigger($reloaded, Element::EVENT_BEFORE_DELETE);
        Event::trigger($reloaded, Element::EVENT_AFTER_DELETE);
    }
    ($this->finish)(true);
    if ($state === 'owned') {
        expect($this->jobs)->toHaveCount(1)
            ->and($this->jobs[0])->toBeInstanceOf(DeleteBunnyStreamVideoJob::class)
            ->and($this->jobs[0]->ownershipProof)->toBe($proof);
    } elseif ($state === 'replaced') {
        expect($this->jobs)->toHaveCount(1)->and($this->jobs[0])->toBeInstanceOf(CreateBunnyStreamVideoJob::class);
    } else {
        expect($this->jobs)->toBeEmpty();
    }
})->with([
    'same handle, different slots' => ['volumeStream', 'owned'],
    'destination handle override' => ['movedStream', 'owned'],
    'legacy link without deletion rights' => ['movedStream', 'legacy'],
    'replacement awaiting upload' => ['volumeStream', 'replaced'],
]);

it('does not rewrite links during a rename in the same volume', function () {
    $this->field->layoutElement = $this->createStub(CustomField::class);
    $this->field->layoutElement->uid = '4894f062-3cde-452e-b4b8-4cd4736d3fe4';
    $asset = ($this->owned)();
    $asset->newLocation = '{folder:1}renamed.mp4';
    $this->elements->expects($this->never())->method('saveElement');
    Event::trigger($asset, Element::EVENT_BEFORE_SAVE, new ModelEvent());
    Event::trigger($asset, Element::EVENT_AFTER_PROPAGATE, new ModelEvent());
    ($this->finish)(true);
    expect($this->jobs)->toBeEmpty()->and(BunnyStreamHelper::getBunnyStreamVideoId($asset))->toBe($this->guid);
});

it('does not transfer a link to a duplicate or a volume without the field', function (bool $duplicate) {
    $this->field->layoutElement = $this->createStub(CustomField::class);
    $this->field->layoutElement->uid = '4894f062-3cde-452e-b4b8-4cd4736d3fe4';
    $asset = ($this->owned)();
    if ($duplicate) {
        $asset->duplicateOf = ($this->owned)();
        $asset->id = 28;
    }
    $asset->newLocation = '{folder:2}video.mp4';
    $this->elements->expects($this->never())->method('saveElement');
    Event::trigger($asset, Element::EVENT_BEFORE_SAVE, new ModelEvent());
    if (!$duplicate) {
        $this->field = null;
    }
    Event::trigger($asset, Element::EVENT_AFTER_PROPAGATE, new ModelEvent());
    ($this->finish)(true);
    expect(BunnyStreamHelper::getBunnyStreamVideoId($asset))->toBeNull();
    if ($duplicate) {
        expect($this->jobs)->toHaveCount(1)->and($this->jobs[0])->toBeInstanceOf(CreateBunnyStreamVideoJob::class)
            ->and($this->jobs[0]->assetId)->toBe(28);
    } else {
        expect($this->jobs)->toBeEmpty();
    }
})->with(['duplicate' => true, 'no destination field' => false]);
