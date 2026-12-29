<?php

use App\Models\Enrollment;
use App\Models\EnrollmentFeeRule;
use App\Models\EnrollmentProgression;
use App\Models\FeeDefinition;
use App\Models\StudentFeeItem;
use App\Services\Finance\ProgressionBilling;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Component;

new class extends Component {
    public $enrollment = '', $kind = 'discount', $definition = '', $value = '', $reason = '';
    public $first = 1, $last = '', $selected = '', $notice = '';

    public function boot(): void
    {
        abort_unless(auth()->user()?->hasAnyRole(['super-admin', 'admin', 'finance-manager']), 403);
    }

    public function updatedEnrollment(): void
    {
        $this->resetExcept('enrollment');
        $this->resetValidation();
        if ($this->enrollment) {
            $this->first = $this->target()?->trimester_sequence ?? 1;
        }
    }

    private function target(): ?EnrollmentProgression
    {
        return EnrollmentProgression::where('enrollment_id', $this->enrollment)
            ->whereIn('status', ['upcoming', 'active'])->orderByDesc('trimester_sequence')->first();
    }

    public function usePreviousDiscount(): void
    {
        $credit = $this->history()->firstOrFail();
        $this->kind = 'discount';
        $this->value = abs((float) $credit->amount);
        $this->notice = 'Check the discount, duration and reason before saving. Nothing has been posted.';
    }

    private function history()
    {
        return StudentFeeItem::where('enrollment_id', $this->enrollment ?: 0)
            ->whereHas('feeDefinition', fn ($q) => $q->where('slug','discount'))
            ->where('amount','<',0)->with('progression')->orderByDesc('charge_date')->orderByDesc('id')->limit(6);
    }

    public function saveRule(): void
    {
        $this->notice = '';
        $this->validate([
            'enrollment' => 'required|integer',
            'kind' => 'required|in:discount,percent,charge,override',
            'value' => 'required|numeric|decimal:0,2|min:'.($this->kind === 'override' ? '0' : '0.01').'|max:'.($this->kind === 'percent' ? '100' : '99999999'),
            'first' => 'required|integer|min:1|max:999',
            'last' => 'nullable|integer|gte:first|max:999',
            'selected' => ['nullable','string','max:150','regex:/^\d+(,\s*\d+)*$/'],
            'reason' => 'required|string|max:180',
            'definition' => 'nullable|integer',
        ]);
        DB::transaction(function () {
            $enrollment = Enrollment::where('status', 'active')->lockForUpdate()->findOrFail($this->enrollment);
            $end = (int) ($enrollment->course->number_of_trimesters ?: 999);
            $terms = $this->selected !== '' ? array_values(array_unique(array_map('intval', explode(',', $this->selected)))) : null;
            if ($this->first > $end || $this->last > $end || ($terms && (min($terms) < $this->first || max($terms) > ($this->last ?: $end)))) {
                throw ValidationException::withMessages(['first' => "Check the trimester range and selection. The course ends at T{$end}."]);
            }
            $definition = FeeDefinition::where('active', true)->where('applies_once', false)
                ->when($this->kind === 'discount', fn ($q) => $q->where('slug', 'discount'),
                    fn ($q) => $q->whereKey($this->definition)->whereNotIn('slug', ['discount','commission']))->first();
            if (!$definition) {
                throw ValidationException::withMessages(['definition' => 'Choose an eligible fee.']);
            }
            $rule = new EnrollmentFeeRule([
                'enrollment_id' => $enrollment->id, 'kind' => $this->kind,
                'fee_definition_id' => $definition->id, 'value' => $this->value,
                'first_term' => $this->first, 'last_term' => $this->last ?: null,
                'terms' => $terms, 'reason' => trim($this->reason), 'created_by' => auth()->id(),
            ]);
            $conflicts = EnrollmentFeeRule::where('enrollment_id', $enrollment->id)->whereNull('ended_by')
                ->whereIn('kind', in_array($this->kind, ['discount','percent']) ? ['discount','percent'] : ['charge','override'])
                ->when(in_array($this->kind, ['charge','override']), fn ($q) => $q->where('fee_definition_id', $definition->id))->get();
            foreach ($conflicts as $other) {
                for ($i = $this->first; $i <= ($this->last ?: $end); $i++) {
                    if ($rule->applies($i) && $other->applies($i)) {
                        throw ValidationException::withMessages(['first' => "Rule #{$other->id} already covers T{$i}. End it or choose other terms."]);
                    }
                }
            }
            $rule->save();
        });
        $this->reset('value','reason','selected','last');
        $this->notice = 'Rule saved. The daily job will apply eligible missing items. You can also post them below.';
    }

    public function endRule(int $id): void
    {
        EnrollmentFeeRule::where('enrollment_id', $this->enrollment)->whereKey($id)
            ->whereNull('ended_by')->update(['ended_by' => auth()->id()]);
        $this->notice = 'Rule ended. Previously posted items remain unchanged.';
    }

    public function post(int $id, string $snapshot): void
    {
        DB::transaction(function () use ($id, $snapshot) {
            $p = $this->target();
            abort_unless($p && $p->id === $id && $p->enrollment->status === 'active', 409);
            if ($p->status === 'upcoming' && !\App\Models\AccountingPeriod::containingDate($p->started_at?->toDateString())->where('status','open')->exists()) {
                throw ValidationException::withMessages(['preview' => 'Open the accounting period before posting upcoming charges.']);
            }
            $rows = app(ProgressionBilling::class)->run($p, true);
            if (!$rows || md5(json_encode($rows)) !== $snapshot || collect($rows)->contains(fn ($r) => str_starts_with($r['action'], 'Review'))) {
                throw ValidationException::withMessages(['preview' => 'Billing changed or needs review. Refresh the preview before posting.']);
            }
        });
        $this->notice = 'Missing items posted. Existing charges and payments were preserved.';
        $this->dispatch('billing-posted');
    }

    public function with(): array
    {
        $target = $this->enrollment ? $this->target() : null;
        $preview = $target ? app(ProgressionBilling::class)->run($target) : [];
        return [
            'accounts' => Enrollment::with('student','course')->where('status', 'active')
                ->withExists(['progressions as upcoming' => fn ($q) => $q->where('status','upcoming')])
                ->orderByDesc('upcoming')->orderBy('id')->get(),
            'definitions' => FeeDefinition::where('active', true)->where('applies_once', false)
                ->whereNotIn('slug', ['discount','commission'])->orderBy('name')->get(),
            'arrangements' => EnrollmentFeeRule::with('definition')->where('enrollment_id', $this->enrollment ?: 0)->latest('id')->get(),
            'target' => $target, 'preview' => $preview,
            'history' => $this->history()->get(),
        ];
    }
};
?>

<details class="border rounded-3 mb-4 p-3" wire:ignore.self>
    <summary class="fw-semibold text-primary">Recurring fees, discounts and billing preview</summary>
    <label class="form-label mt-3 w-100">Student and course
        <select class="form-select mt-1" wire:model.live="enrollment">
            <option value="">Choose an enrollment</option>
            @foreach($accounts as $account)
                <option value="{{ $account->id }}">{{ $account->upcoming ? 'Upcoming · ' : '' }}{{ $account->student?->admission_number }} · {{ $account->student?->first_name }} {{ $account->student?->last_name }} · {{ $account->course?->title }} (#{{ $account->id }})</option>
            @endforeach
        </select>
    </label>
    @if($enrollment)
        @if($history->count())
            <div class="bg-light p-2 rounded mb-3 small">Recent discounts (KES)
                @foreach($history as $credit)
                    <span class="ms-2">T{{ $credit->progression?->trimester_sequence }} · {{ number_format(abs($credit->amount), 2) }}</span>
                @endforeach
                <button type="button" wire:click="usePreviousDiscount" class="btn btn-sm btn-outline-primary ms-2">Use latest amount</button>
            </div>
        @endif
        @foreach($arrangements as $rule)
            <div class="border-bottom py-2 d-flex align-items-center gap-2 flex-wrap" wire:key="rule-{{ $rule->id }}">
                <strong>#{{ $rule->id }} {{ ucfirst($rule->kind) }} · {{ $rule->definition->name }}</strong>
                {{ number_format($rule->value,2) }} {{ $rule->kind === 'percent' ? '%' : 'KES' }}
                · {{ $rule->terms ? 'Terms '.implode(', ', $rule->terms) : 'T'.$rule->first_term.' to '.($rule->last_term ? 'T'.$rule->last_term : 'course end') }}
                · {{ $rule->reason }}
                @if($rule->ended_by)
                    <span class="badge bg-secondary">Ended</span>
                @else
                    <button class="btn btn-sm btn-outline-danger ms-auto" wire:click="endRule({{ $rule->id }})" wire:confirm="End this rule for future postings? Posted fees will remain unchanged.">End rule</button>
                @endif
            </div>
        @endforeach
        <form wire:submit="saveRule" class="row g-2 my-3">
            <label class="col-md-4">New arrangement
                <select class="form-select" wire:model.live="kind">
                    <option value="discount">Fixed discount</option>
                    <option value="percent">Percentage discount on one fee</option>
                    <option value="charge">Additional fee if missing</option>
                    <option value="override">Set a fee amount</option>
                </select>
            </label>
            @if($kind !== 'discount')
                <label class="col-md-5">Fee
                    <select class="form-select" wire:model="definition" required>
                        <option value="">Choose a fee</option>
                        @foreach($definitions as $fee)<option value="{{ $fee->id }}">{{ $fee->name }}</option>@endforeach
                    </select>
                </label>
            @endif
            <label class="col-md-3">{{ $kind === 'percent' ? 'Percent' : 'Amount (KES)' }}<input type="number" step=".01" class="form-control" wire:model="value" required></label>
            <div class="w-100"></div>
            <label class="col-md-2">From T<input type="number" class="form-control" wire:model="first" min="1" required></label>
            <label class="col-md-2">Through T<input type="number" class="form-control" wire:model="last" placeholder="Course end"></label>
            <label class="col-md-3">Only these terms<input class="form-control" wire:model="selected" placeholder="Optional, e.g. 2, 4, 6"></label>
            <label class="col-md-5">Reason<input class="form-control" wire:model="reason" maxlength="180" required></label>
            <div class="small text-muted">For a one-off, enter the same start and end. To change a rule, end it and save a replacement. Posted items must be edited separately.</div>
            <div><button type="submit" class="btn btn-outline-primary" wire:loading.attr="disabled">Save rule</button></div>
        </form>
        @foreach($errors->all() as $error)<div class="text-danger" role="alert">{{ $error }}</div>@endforeach
        @if($notice)<div class="alert alert-success" role="status">{{ $notice }}</div>@endif
        @if($target)
            @if($preview && app(\App\Services\Finance\ProgressionBilling::class)->needsDiscountDecision($target))
                <div class="alert alert-warning">Automatic billing is on hold because the last two trimester discounts differ. Confirm the approved amount. Save a rule above to continue the discount. To bill this term without it, review and post the items below.</div>
            @endif
            @if($preview && !\App\Models\AccountingPeriod::containingDate($target->started_at?->toDateString())->where('status','open')->exists())
                <div class="alert alert-warning">No open accounting period for this start date. Open it before posting so the general ledger can record new charges.</div>
            @endif
            <h6 class="mt-3">T{{ $target->trimester_sequence }} · {{ ucfirst($target->status) }} · {{ $target->trimester?->name }}</h6>
            <div class="table-responsive"><table class="table table-sm">
                <thead><tr><th>Fee</th><th>Source</th><th class="text-end">KES</th></tr></thead>
                <tbody>
                @foreach($target->feeItems as $item)
                    <tr><td>{{ $item->description }}</td><td>Posted #{{ $item->id }}</td><td class="text-end">{{ number_format($item->amount,2) }}</td></tr>
                @endforeach
                @foreach($preview as $row)
                    <tr class="table-light"><td>{{ $row['description'] }}</td><td>{{ $row['action'] }}</td><td class="text-end">{{ is_null($row['amount']) ? 'Check' : number_format($row['amount'],2) }}</td></tr>
                @endforeach
                </tbody>
            </table></div>
            @if(collect($preview)->contains(fn ($r) => str_starts_with($r['action'], 'Review')))
                <p class="text-warning">Review flagged items in Student Fee Items. Link unassigned charges to their correct progression before posting.</p>
            @elseif($preview)
                <button class="btn btn-primary" wire:loading.attr="disabled" wire:click="post({{ $target->id }}, '{{ md5(json_encode($preview)) }}')" wire:confirm="Post the missing items shown above?">Post missing items · KES {{ number_format(array_sum(array_column($preview, 'amount')),2) }}</button>
            @else
                <p class="text-muted">No missing items to post.</p>
            @endif
        @endif
    @endif
</details>
