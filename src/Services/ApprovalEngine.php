<?php

namespace Wezlo\FilamentApproval\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Wezlo\FilamentApproval\Enums\ActionType;
use Wezlo\FilamentApproval\Enums\ApprovalStatus;
use Wezlo\FilamentApproval\Enums\StepInstanceStatus;
use Wezlo\FilamentApproval\Events\ApprovalCompleted;
use Wezlo\FilamentApproval\Events\ApprovalRejected;
use Wezlo\FilamentApproval\Events\ApprovalStepCompleted;
use Wezlo\FilamentApproval\Events\ApprovalSubmitted;
use Wezlo\FilamentApproval\Models\Approval;
use Wezlo\FilamentApproval\Models\ApprovalFlow;
use Wezlo\FilamentApproval\Models\ApprovalStepInstance;
use Wezlo\FilamentApproval\Notifications\ApprovalApprovedNotification;
use Wezlo\FilamentApproval\Notifications\ApprovalRejectedNotification;
use Wezlo\FilamentApproval\Notifications\ApprovalRequestedNotification;

class ApprovalEngine
{
    /** @var (\Closure(Model, \Wezlo\FilamentApproval\Models\ApprovalStep): bool)|null */
    protected static ?\Closure $skipStepsUsing = null;

    public static function skipStepsUsing(?\Closure $callback): void
    {
        static::$skipStepsUsing = $callback;
    }

    public function submit(Model $approvable, ?ApprovalFlow $flow = null, string|int|null $submittedBy = null, ?string $comment = null): Approval
    {
        $flow ??= ApprovalFlow::forModel($approvable)->firstOrFail();
        $submittedBy ??= auth()->id();

        return DB::transaction(function () use ($approvable, $flow, $submittedBy, $comment) {
            $approval = Approval::create([
                'approval_flow_id' => $flow->id,
                'approvable_type' => $approvable->getMorphClass(),
                'approvable_id' => $approvable->getKey(),
                'status' => ApprovalStatus::Pending,
                'submitted_by' => $submittedBy,
                'submitted_at' => now(),
            ]);

            foreach ($flow->steps as $step) {
                $skip = static::$skipStepsUsing && (static::$skipStepsUsing)($approvable, $step);
                $approverIds = $skip ? [] : $step->resolveApproverIds($approvable);

                ApprovalStepInstance::create([
                    'approval_id' => $approval->id,
                    'approval_step_id' => $step->id,
                    'order' => $step->order,
                    'type' => $step->type,
                    'status' => $skip ? StepInstanceStatus::Skipped : StepInstanceStatus::Pending,
                    'required_approvals' => $step->required_approvals,
                    'assigned_approver_ids' => $approverIds,
                ]);
            }

            $approval->actions()->create([
                'user_id' => $submittedBy,
                'type' => ActionType::Submitted,
                'comment' => $comment,
            ]);

            $this->activateNextStep($approval);

            event(new ApprovalSubmitted($approval));
            $this->fireModelCallback($approvable, 'onApprovalSubmitted', $approval);

            return $approval;
        });
    }

    public function approve(ApprovalStepInstance $stepInstance, string|int|null $userId, ?string $comment = null): void
    {
        DB::transaction(function () use ($stepInstance, $userId, $comment) {
            $approval = $stepInstance->approval;

            $approval->actions()->create([
                'approval_step_instance_id' => $stepInstance->id,
                'user_id' => $userId,
                'type' => ActionType::Approved,
                'comment' => $comment,
            ]);

            $stepInstance->increment('received_approvals');
            $stepInstance->refresh();

            if ($stepInstance->received_approvals >= $stepInstance->required_approvals) {
                $stepInstance->update([
                    'status' => StepInstanceStatus::Approved,
                    'completed_at' => now(),
                ]);

                event(new ApprovalStepCompleted($stepInstance));
                $this->fireModelCallback($approval->approvable, 'onApprovalStepCompleted', $stepInstance);

                $this->activateNextStep($approval->refresh());
            }
        });
    }

    public function reject(ApprovalStepInstance $stepInstance, string|int|null $userId, ?string $comment = null): void
    {
        DB::transaction(function () use ($stepInstance, $userId, $comment) {
            $approval = $stepInstance->approval;

            $approval->actions()->create([
                'approval_step_instance_id' => $stepInstance->id,
                'user_id' => $userId,
                'type' => ActionType::Rejected,
                'comment' => $comment,
            ]);

            $stepInstance->update([
                'status' => StepInstanceStatus::Rejected,
                'completed_at' => now(),
            ]);

            $approval->stepInstances()
                ->where('status', StepInstanceStatus::Pending)
                ->update(['status' => StepInstanceStatus::Skipped]);

            $approval->update([
                'status' => ApprovalStatus::Rejected,
                'completed_at' => now(),
            ]);

            event(new ApprovalRejected($approval));
            $this->fireModelCallback($approval->approvable, 'onApprovalRejected', $approval);

            // $this->notifySubmitter($approval, ApprovalRejectedNotification::class);
        });
    }

    public function comment(Approval $approval, string|int $userId, string $comment, ?ApprovalStepInstance $stepInstance = null): void
    {
        $action = $approval->actions()->create([
            'approval_step_instance_id' => $stepInstance?->id,
            'user_id' => $userId,
            'type' => ActionType::Commented,
            'comment' => $comment,
        ]);

        $this->fireModelCallback($approval->approvable, 'onApprovalCommented', $action);
    }

    public function delegate(ApprovalStepInstance $stepInstance, string|int $fromUserId, string|int $toUserId, ?string $reason = null): void
    {
        DB::transaction(function () use ($stepInstance, $fromUserId, $toUserId, $reason) {
            $stepInstance->delegations()->create([
                'from_user_id' => $fromUserId,
                'to_user_id' => $toUserId,
                'reason' => $reason,
                'delegated_at' => now(),
            ]);

            $stepInstance->approval->actions()->create([
                'approval_step_instance_id' => $stepInstance->id,
                'user_id' => $fromUserId,
                'type' => ActionType::Delegated,
                'comment' => $reason,
                'metadata' => ['delegated_to' => $toUserId],
            ]);

            // ApprovalRequestedNotification::send($stepInstance, $toUserId);
            $this->fireModelCallback($stepInstance->approval->approvable, 'onApprovalDelegated', $stepInstance, $fromUserId, $toUserId);
        });
    }

    public function cancel(Approval $approval): void
    {
        DB::transaction(function () use ($approval) {
            $approval->stepInstances()
                ->whereIn('status', [StepInstanceStatus::Pending, StepInstanceStatus::Waiting])
                ->update(['status' => StepInstanceStatus::Skipped]);

            $approval->update([
                'status' => ApprovalStatus::Cancelled,
                'completed_at' => now(),
            ]);

            $this->fireModelCallback($approval->approvable, 'onApprovalCancelled', $approval);
        });
    }

    public function activateNextStep(Approval $approval): void
    {
        $nextStep = $approval->stepInstances()
            ->where('status', StepInstanceStatus::Pending)
            ->orderBy('order')
            ->first();

        if (! $nextStep) {
            $approval->update([
                'status' => ApprovalStatus::Approved,
                'completed_at' => now(),
            ]);

            event(new ApprovalCompleted($approval));
            $this->fireModelCallback($approval->approvable, 'onApprovalApproved', $approval);

            // $this->notifySubmitter($approval, ApprovalApprovedNotification::class);

            return;
        }

        $slaDeadline = null;
        $step = $nextStep->step;

        if ($step->sla_hours) {
            $slaDeadline = now()->addHours($step->sla_hours);
        }

        $nextStep->update([
            'status' => StepInstanceStatus::Waiting,
            'activated_at' => now(),
            'sla_deadline' => $slaDeadline,
        ]);

        foreach ($nextStep->assigned_approver_ids as $userId) {
            // ApprovalRequestedNotification::send($nextStep, $userId);
        }
    }

    /**
     * Fire a lifecycle callback on the approvable model if the method exists.
     */
    protected function fireModelCallback(?Model $approvable, string $method, mixed ...$args): void
    {
        if ($approvable && method_exists($approvable, $method)) {
            $approvable->$method(...$args);
        }
    }

    protected function notifySubmitter(Approval $approval, string $notificationClass): void
    {
        if ($approval->submitted_by) {
            // $notificationClass::send($approval, $approval->submitted_by);
        }
    }
}
