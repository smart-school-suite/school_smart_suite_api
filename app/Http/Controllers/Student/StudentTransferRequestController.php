<?php

namespace App\Http\Controllers\Student;

use App\Http\Controllers\Controller;
use App\Http\Requests\StudentTransfer\ApproveTransferRequest;
use App\Http\Requests\StudentTransfer\CreateTransferRequest;
use App\Http\Requests\StudentTransfer\DecideTransferRequest;
use App\Http\Resources\StudentTransfer\StudentTransferRequestResource;
use App\Services\ApiResponseService;
use App\Services\Student\StudentTransferRequestService;
use Illuminate\Http\Request;

/** Transfer requests: sent by a student's branch, decided by the receiving branch. */
class StudentTransferRequestController extends Controller
{
    public function __construct(private StudentTransferRequestService $transfers) {}

    public function index(Request $request)
    {
        $direction = $request->query('direction') === 'outgoing' ? 'outgoing' : 'incoming';
        $requests = $this->transfers->list($this->school($request), $direction, $request->query('status'));

        return ApiResponseService::success('Transfer Requests Fetched Successfully', StudentTransferRequestResource::collection($requests), null, 200);
    }

    public function destinations(Request $request)
    {
        $destinations = $this->transfers->destinations($this->school($request), $request->query('search'));

        return ApiResponseService::success('Destinations Fetched Successfully', $destinations, null, 200);
    }

    public function eligibility(Request $request, string $studentId)
    {
        return ApiResponseService::success('Transfer Eligibility Fetched Successfully', $this->transfers->eligibility($this->school($request), $studentId), null, 200);
    }

    public function store(CreateTransferRequest $request)
    {
        $created = $this->transfers->create($this->school($request), $request->user(), $request->validated());

        return ApiResponseService::success('Transfer Requested Successfully', new StudentTransferRequestResource($created), null, 201);
    }

    public function show(Request $request, string $transferRequestId)
    {
        $details = $this->transfers->show($this->school($request), $transferRequestId);

        return ApiResponseService::success('Transfer Request Fetched Successfully', [
            'request' => new StudentTransferRequestResource($details['request']),
            'direction' => $details['direction'],
            'dossier' => $details['dossier'],
            'placement_options' => $details['placement_options'],
        ], null, 200);
    }

    public function approve(ApproveTransferRequest $request, string $transferRequestId)
    {
        $approved = $this->transfers->approve($this->school($request), $request->user(), $transferRequestId, $request->validated());

        return ApiResponseService::success('Transfer Approved Successfully', new StudentTransferRequestResource($approved), null, 200);
    }

    public function reject(DecideTransferRequest $request, string $transferRequestId)
    {
        $rejected = $this->transfers->reject($this->school($request), $request->user(), $transferRequestId, $request->validated('note'));

        return ApiResponseService::success('Transfer Rejected Successfully', new StudentTransferRequestResource($rejected), null, 200);
    }

    public function cancel(DecideTransferRequest $request, string $transferRequestId)
    {
        $cancelled = $this->transfers->cancel($this->school($request), $request->user(), $transferRequestId, $request->validated('note'));

        return ApiResponseService::success('Transfer Request Cancelled Successfully', new StudentTransferRequestResource($cancelled), null, 200);
    }

    private function school(Request $request): object
    {
        return $request->attributes->get('currentSchool');
    }
}
