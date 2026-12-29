<?php

namespace Noo\CraftBunnyStream\jobs;

use Craft;
use craft\elements\Asset;
use craft\helpers\Queue;
use craft\i18n\Translation;
use craft\queue\BaseJob;
use Noo\CraftBunnyStream\exceptions\AssetBusyException;
use Noo\CraftBunnyStream\exceptions\MissingConfigurationException;
use Noo\CraftBunnyStream\helpers\BunnyStreamHelper;
use Symfony\Component\Process\Exception\RuntimeException as ProcessRuntimeException;
use Throwable;
use yii\queue\RetryableJobInterface;

class CreateBunnyStreamVideoJob extends BaseJob implements RetryableJobInterface
{
    private const RETRY_DELAYS = [15, 30];

    public int $assetId;
    public int $attempt = 0;
    public int $busyWait = 0;
    public ?int $siteId = null;

    public function execute($queue): void
    {
        try {
            $asset = Craft::$app->getElements()->getElementById($this->assetId, Asset::class, $this->siteId ?? '*');
            // Jobs describe desired state, not a file snapshot. A deleted asset or
            // an asset already linked by another job/CLI process needs no upload.
            BunnyStreamHelper::updateOrCreateBunnyStreamAsset($asset, createOnly: true);
        } catch (MissingConfigurationException $error) {
            throw $error;
        } catch (Throwable $error) {
            // A native retry stays reserved until the entire upload TTR expires.
            $retry = clone $this;
            if ($error instanceof AssetBusyException) {
                // An earlier binary upload may still hold the mutex. Waiting
                // for it shouldn't use up the replacement's API attempts.
                if ($this->busyWait >= $this->getTtr()) {
                    throw $error;
                }
                $delay = min(60, 15 + $this->busyWait);
                $retry->busyWait += $delay;
            } else {
                $delay = self::RETRY_DELAYS[$this->attempt] ?? throw $error;
                $retry->attempt++;
            }

            if (Queue::push($retry, null, $delay) === null) {
                throw $error;
            }
            Craft::warning("Retrying Bunny Stream creation for asset #{$this->assetId} in $delay seconds.", __METHOD__);
        }
    }

    public static function schedule(int $assetId, ?int $siteId = null): void
    {
        BunnyStreamHelper::afterCommit(static fn() => Queue::push(new self([
            'assetId' => $assetId,
            'siteId' => $siteId,
        ])));
    }

    public function getTtr(): int
    {
        // A binary PUT is bounded at an hour; allow time for metadata and the save.
        return 3900;
    }

    public function canRetry($attempt, $error): bool
    {
        // execute() retries its own errors. It can't if the queue's child process
        // was killed, so let that job run again once its reservation expires.
        return $attempt < 3 && $error instanceof ProcessRuntimeException;
    }

    protected function defaultDescription(): ?string
    {
        return Translation::prep('bunny-stream', 'Creating Bunny Stream video');
    }
}
