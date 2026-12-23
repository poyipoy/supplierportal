<?php

namespace App\Contracts\Queue;

/**
 * A queued job that works on one domain record. The record is stamped into the
 * payload (QueuePayloadMeta) and copied to failed_jobs, so a failed job can be
 * found by its record and replayed through that record's own service.
 */
interface IdentifiesQueueEntity
{
    public const EXPORT_JOB = 'export_job';

    public const LOCAL_PROCUREMENT_IMPORT = 'local_procurement_import';

    public const CONVERSATION = 'conversation';

    public const NEGOTIATION_THREAD = 'negotiation_thread';

    /**
     * key: optional delivery identity (an import's runKey), used to check that the
     * record still belongs to this delivery before a raw replay.
     *
     * @return array{type: string, id: int, key?: string}|null
     */
    public function queueEntity(): ?array;
}
