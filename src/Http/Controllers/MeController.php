<?php

namespace ArieTimmerman\Laravel\SCIMServer\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Database\Eloquent\Model;
use ArieTimmerman\Laravel\SCIMServer\ResourceType;
use ArieTimmerman\Laravel\SCIMServer\PolicyDecisionPoint;
use ArieTimmerman\Laravel\SCIMServer\Exceptions\SCIMException;

class MeController extends ResourceController
{
    private function subject(Request $request, ResourceType $type): Model
    {
        $subject = $request->user();
        if (!$subject) {
            throw new SCIMException('Authentication required', 401);
        }
        $id = method_exists($subject, 'getUserId') ? $subject->getUserId() : $subject->getAuthIdentifier();
        $object = $type->getQuery()->with($type->getWithRelations())->find($id);
        if (!$object) {
            throw new SCIMException('This is not a registered user', 404);
        }
        return $object;
    }

    public function createMe(Request $request, PolicyDecisionPoint $pdp)
    {
        $resourceType = ResourceType::user();

        return parent::create($request, $pdp, $resourceType, true);
    }

    public function getMe(Request $request, PolicyDecisionPoint $pdp)
    {
        $resourceType = ResourceType::user();
        return $this->showResource($request, $pdp, $resourceType, $this->subject($request, $resourceType), true);
    }

    public function replaceMe(Request $request, PolicyDecisionPoint $pdp)
    {
        $resourceType = ResourceType::user();
        return $this->replace($request, $pdp, $resourceType, $this->subject($request, $resourceType), true);
    }

    public function updateMe(Request $request, PolicyDecisionPoint $pdp)
    {
        $resourceType = ResourceType::user();
        return $this->update($request, $pdp, $resourceType, $this->subject($request, $resourceType), true);
    }
}
