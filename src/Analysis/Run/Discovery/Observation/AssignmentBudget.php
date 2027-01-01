<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Discovery\Observation;

use Qualimetrix\Core\Path\AbsolutePath;

/** Allocate these counters once per invocation. Retries reuse the request allowance. */
final readonly class AssignmentBudget
{
    public InventoryBudget $walk;
    public InventoryBudget $choice;
    public InventoryBudget $publication;
    public InventoryBudget $retention;
    public InventoryBudget $delivery;
    public InventoryBudget $final;
    public InventoryBudget $samples;
    public InventoryBudget $headers;
    public InventoryBudget $index;
    public InventoryBudget $requests;

    public function __construct(
        public AbsolutePath $project,
        public InventoryBudget $rereads,
        ?int $headerEntries = null,
        ?int $requestEntries = null,
    ) {
        $work = $rereads->supporting($project);
        $this->walk = $work->pass('Assignment candidate walk');
        $this->choice = $work->pass('Assignment regular targets');
        $this->publication = $work->pass('Assignment candidate publication');
        $this->retention = $work->pass('Assignment retained routes');
        $this->delivery = $work->pass('Assignment delivery confirmation');
        $this->final = $work->pass('Assignment final confirmation');
        $this->samples = $work->pass('Assignment source inventory');
        $this->headers = $work->pass('Assignment header observations', $headerEntries);
        $this->index = $work->pass('Assignment delivery index');
        $this->requests = $work->pass('Assignment input requests', $requestEntries);
    }
}
