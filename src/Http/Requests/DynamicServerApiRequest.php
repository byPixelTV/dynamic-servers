<?php

namespace ByPixelTV\Dynamicservers\Http\Requests;

use App\Http\Requests\Api\Application\ApplicationApiRequest;
use App\Services\Acl\Api\AdminAcl;

class DynamicServerApiRequest extends ApplicationApiRequest
{
    protected ?string $resource = 'dynamicTemplate';

    public function authorize(): bool
    {
        $this->permission = $this->isMethodSafe() ? AdminAcl::READ : AdminAcl::WRITE;
        $action = match ($this->route()->getActionMethod()) {
            'create' => 'createServer',
            'index', 'show', 'status' => 'view',
            default => 'update',
        };

        return parent::authorize() && $this->user()->can("{$action} dynamicTemplate");
    }
}
