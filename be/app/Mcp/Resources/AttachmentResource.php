<?php

declare(strict_types=1);

namespace App\Mcp\Resources;

use App\Constants\Permissions;
use App\Mcp\Exceptions\McpForbiddenException;
use App\Mcp\Exceptions\McpUnauthorizedException;
use App\Mcp\Support\McpAuthorizer;
use App\Mcp\Support\McpContext;
use App\Models\Acceptance;
use App\Models\Attachment;
use App\Models\ChangeRequest;
use App\Models\ConstructionLog;
use App\Models\Contract;
use App\Models\Cost;
use App\Models\Defect;
use App\Models\EquipmentRental;
use App\Models\MaterialBill;
use App\Models\Project;
use App\Models\Subcontractor;
use App\Models\Supplier;
use App\Models\User;
use App\Services\AuthorizationService;
use Illuminate\Database\Eloquent\Model;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Contracts\HasUriTemplate;
use Laravel\Mcp\Server\Resource;
use Laravel\Mcp\Support\UriTemplate;

class AttachmentResource extends Resource implements HasUriTemplate
{
    protected string $name = 'attachment_metadata';

    protected string $title = 'Metadata tệp đính kèm (URL / Glide URL)';

    protected string $description = 'Trả về metadata và URL/Glide URL của tệp đính kèm sau khi kiểm tra quyền xem trên attachable entity. Tuyệt đối không trả nội dung nhị phân hoặc base64.';

    protected string $mimeType = 'application/json';

    public function uriTemplate(): UriTemplate
    {
        return new UriTemplate('bedcrm://attachments/{id}');
    }

    public function handle(
        Request $request,
        McpAuthorizer $authorizer,
        AuthorizationService $authz
    ): Response {
        try {
            $ctx = McpContext::resolve();
            $authorizer->authorize($ctx, 'mcp:read');
        } catch (McpUnauthorizedException|McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        $attachmentId = (int) $request->get('id');
        if ($attachmentId <= 0) {
            return Response::error('Tham số attachment id không hợp lệ.');
        }

        $attachment = Attachment::find($attachmentId);
        if (! $attachment instanceof Attachment) {
            return Response::error("Không tìm thấy tệp đính kèm #{$attachmentId}.");
        }

        if (! $this->canViewAttachment($ctx->user, $attachment, $authz)) {
            return Response::error("Người dùng không có quyền xem tệp đính kèm #{$attachment->id}.");
        }

        $filePath = ltrim((string) ($attachment->file_path ?? ''), '/');
        $rawUrl = (string) ($attachment->file_url ?? '');

        if ($rawUrl !== '') {
            $url = str_starts_with($rawUrl, 'http') ? $rawUrl : asset($rawUrl);
        } elseif ($filePath !== '') {
            $url = asset('storage/'.$filePath);
        } else {
            $url = null;
        }

        $mimeType = (string) ($attachment->mime_type ?? '');
        $glideUrl = ($filePath !== '' && str_starts_with($mimeType, 'image/'))
            ? url('/img/'.$filePath)
            : null;

        return Response::json([
            'id' => $attachment->id,
            'original_name' => $attachment->original_name ?? $attachment->file_name,
            'mime_type' => $attachment->mime_type,
            'file_size' => (int) ($attachment->file_size ?? 0),
            'url' => $url,
            'glide_url' => $glideUrl,
            'attachable_type' => $attachment->attachable_type,
            'attachable_id' => $attachment->attachable_id,
            'created_at' => $attachment->created_at?->toISOString(),
        ]);
    }

    private function canViewAttachment(User $user, Attachment $attachment, AuthorizationService $authz): bool
    {
        if ($user->isSuperAdmin()) {
            return true;
        }

        $attachable = $attachment->attachable;

        if (! $attachable instanceof Model) {
            return $attachment->uploaded_by === $user->id
                || $authz->can($user, Permissions::DOCUMENT_VIEW);
        }

        $project = $this->resolveProjectScope($attachable);
        $permissions = $this->permissionsForAttachable($attachable);

        foreach ($permissions as $permission) {
            if ($authz->can($user, $permission, $project)) {
                return true;
            }
        }

        return false;
    }

    private function resolveProjectScope(Model $attachable): Project|int|null
    {
        if ($attachable instanceof Project) {
            return $attachable;
        }

        $projectId = $attachable->getAttribute('project_id');

        return is_numeric($projectId) ? (int) $projectId : null;
    }

    /**
     * @return array<int, string>
     */
    private function permissionsForAttachable(Model $attachable): array
    {
        return match ($attachable::class) {
            Project::class => [Permissions::PROJECT_VIEW, Permissions::PROJECT_DOCUMENT_VIEW, Permissions::DOCUMENT_VIEW],
            Cost::class => [Permissions::COST_VIEW, Permissions::FINANCE_VIEW],
            Contract::class => [Permissions::CONTRACT_VIEW, Permissions::PROJECT_VIEW],
            Acceptance::class => [Permissions::ACCEPTANCE_VIEW, Permissions::PROJECT_VIEW],
            ConstructionLog::class => [Permissions::LOG_VIEW, Permissions::PROJECT_VIEW],
            Defect::class => [Permissions::DEFECT_VIEW, Permissions::PROJECT_VIEW],
            MaterialBill::class => [Permissions::MATERIAL_VIEW, Permissions::PROJECT_VIEW],
            Subcontractor::class => [Permissions::SUBCONTRACTOR_VIEW, Permissions::PROJECT_VIEW],
            Supplier::class => [Permissions::SUPPLIER_VIEW, Permissions::MATERIAL_VIEW],
            EquipmentRental::class => [Permissions::EQUIPMENT_VIEW, Permissions::PROJECT_VIEW],
            ChangeRequest::class => [Permissions::CHANGE_REQUEST_VIEW, Permissions::PROJECT_VIEW],
            default => [Permissions::DOCUMENT_VIEW, Permissions::PROJECT_VIEW],
        };
    }
}
