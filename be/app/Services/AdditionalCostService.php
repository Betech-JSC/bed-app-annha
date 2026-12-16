<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AdditionalCost;
use App\Models\Attachment;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

class AdditionalCostService
{
    /**
     * Create or update a draft AdditionalCost for a project.
     *
     * Always enforces `status = 'draft'` on creation and blocks editing
     * any record that is no longer in `draft` status.
     *
     * @param  array<string, mixed>  $data
     */
    public function upsert(
        Project $project,
        array $data,
        ?AdditionalCost $additionalCost = null,
        ?User $actor = null
    ): AdditionalCost {
        return DB::transaction(function () use ($project, $data, $additionalCost, $actor): AdditionalCost {
            $attachmentIds = $this->extractAttachmentIds($data);

            if (! $additionalCost instanceof AdditionalCost) {
                $payload = [
                    'project_id' => $project->id,
                    'proposed_by' => $actor?->id,
                    'amount' => $data['amount'],
                    'description' => (string) $data['description'],
                    'status' => 'draft',
                ];

                if (array_key_exists('defect_id', $data)) {
                    $payload['defect_id'] = $data['defect_id'];
                }

                if (array_key_exists('task_id', $data)) {
                    $payload['task_id'] = $data['task_id'];
                }

                $additionalCost = AdditionalCost::create($payload);
            } else {
                if ((int) $additionalCost->project_id !== (int) $project->id) {
                    throw new InvalidArgumentException(
                        "Chi phí phát sinh #{$additionalCost->id} không thuộc dự án #{$project->id}."
                    );
                }

                if ($additionalCost->status !== 'draft') {
                    throw new RuntimeException(
                        "Chỉ có thể chỉnh sửa chi phí phát sinh ở trạng thái nháp (draft). Trạng thái hiện tại: '{$additionalCost->status}'."
                    );
                }

                $updates = [];

                if (array_key_exists('amount', $data)) {
                    $updates['amount'] = $data['amount'];
                }

                if (array_key_exists('description', $data)) {
                    $updates['description'] = (string) $data['description'];
                }

                if (array_key_exists('defect_id', $data)) {
                    $updates['defect_id'] = $data['defect_id'];
                }

                if (array_key_exists('task_id', $data)) {
                    $updates['task_id'] = $data['task_id'];
                }

                if ($updates !== []) {
                    $additionalCost->fill($updates);
                    $additionalCost->save();
                }
            }

            if ($attachmentIds !== []) {
                Attachment::whereIn('id', $attachmentIds)->update([
                    'attachable_type' => AdditionalCost::class,
                    'attachable_id' => $additionalCost->id,
                ]);
            }

            /** @var AdditionalCost $fresh */
            $fresh = $additionalCost->fresh(['proposer', 'approver', 'attachments']);

            return $fresh;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<int, int>
     */
    private function extractAttachmentIds(array $data): array
    {
        if (! isset($data['attachment_ids']) || ! is_array($data['attachment_ids'])) {
            return [];
        }

        $ids = [];
        foreach ($data['attachment_ids'] as $id) {
            $intId = (int) $id;
            if ($intId > 0) {
                $ids[] = $intId;
            }
        }

        return array_values(array_unique($ids));
    }
}
