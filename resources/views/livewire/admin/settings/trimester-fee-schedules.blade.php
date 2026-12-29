<?php

use App\Models\{Course, FeeDefinition, Trimester, TrimesterFeeRule};
use App\Services\Finance\TrimesterFees;
use App\Services\Finance\FeeReviewReminder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Component;

new class extends Component {
    public string $recipients = '';
    public $term = '', $course = '', $fee = '', $cohort = '', $sequence = '', $amount = '', $note = '';
    public $additional = [], $copyTo = '';
    public $decision = 'set', $parts = [], $notice = '';
    #[\Livewire\Attributes\Locked] public $editing = null;
    #[\Livewire\Attributes\Locked] public $preview = null;

    public function boot(): void
    {
        abort_unless(auth()->user()?->hasAnyRole(['super-admin','admin','finance-manager']),403);
    }

    public function mount(): void
    {
        $this->term = Trimester::whereDate('start_date','>',today())->orderBy('start_date')->value('id')
            ?? Trimester::latest('start_date')->value('id');
        if (request()->integer('billing') && Trimester::whereKey(request()->integer('billing'))->exists()) {
            $this->term = request()->integer('billing');
        }
        $this->recipients = implode(', ',app(FeeReviewReminder::class)->addresses());
        $this->course = Course::where('code','HSS5')->value('id') ?? Course::orderBy('title')->value('id');
        $this->clearForm();
    }

    public function updatedTerm(): void { $this->clearForm(); }
    public function updatedCourse(): void { $this->clearForm(); }

    public function clearForm(): void
    {
        $this->resetExcept('term','course','recipients');
        $this->resetValidation();
        $this->fee = FeeDefinition::where('slug','exam-fee')->value('id');
    }

    private function rule(int $id): TrimesterFeeRule
    {
        return app(TrimesterFees::class)->rules((int)$this->term,(int)$this->course)->firstWhere('id',$id) ?? abort(404);
    }

    public function addPart(): void { $this->parts[] = ['name'=>'','amount'=>'']; }
    public function removePart(int $index): void { unset($this->parts[$index]); $this->parts = array_values($this->parts); }

    public function editRule(int $id, bool $copy = false): void
    {
        $rule = $this->rule($id);
        $this->clearForm();
        $this->editing = !$copy && $rule->status === 'draft' ? $id : null;
        $this->fee = $rule->fee_definition_id;
        $this->cohort = $rule->cohort_id ?? '';
        $this->sequence = $rule->sequence ?? '';
        $this->decision = $rule->decision;
        $this->amount = $rule->amount;
        $this->note = $rule->source;
        $this->parts = DB::table('trimester_fee_schedule_components')->where('rule_id',$id)
            ->orderBy('id')->get(['name','amount'])->map(fn ($part)=>(array)$part)->all();
    }

    public function copyForward(int $id): void
    {
        $this->validate(['copyTo'=>'required|integer|exists:trimesters,id']);
        $to = Trimester::findOrFail($this->copyTo);
        if ($to->start_date <= Trimester::findOrFail($this->term)->start_date) {
            throw ValidationException::withMessages(['copyTo'=>'Choose a later billing trimester.']);
        }
        $this->editRule($id,true);
        $this->term = $to->id;
        $this->notice = "Copied #{$id} into the editor. Check the progression and amount, then save the new draft.";
    }

    public function saveDraft(): void
    {
        $this->validate([
            'additional'=>'array|max:24','additional.*'=>'integer|distinct|exists:trimesters,id',
            'term'=>'required|integer|exists:trimesters,id','course'=>'required|integer|exists:courses,id',
            'fee'=>'required|integer|exists:fee_definitions,id','cohort'=>'nullable|integer|exists:trimesters,id',
            'sequence'=>'nullable|integer|min:1|max:999','decision'=>'required|in:default,set,skip',
            'note'=>'required|string|max:190','parts'=>'array|max:100',
            'parts.*.name'=>'required|string|max:150','parts.*.amount'=>'required|numeric|decimal:0,2|min:0.01|max:9999999',
            'amount'=>'nullable|numeric|decimal:0,2|min:0.01|max:99999999',
        ]);
        $fee = FeeDefinition::where('active',true)->where('applies_once',false)
            ->whereNotIn('slug',['discount','commission','tuition_fee'])->findOrFail($this->fee);
        if ($this->cohort && Trimester::findOrFail($this->cohort)->start_date > Trimester::findOrFail($this->term)->start_date) {
            throw ValidationException::withMessages(['cohort'=>'Choose a cohort starting on or before the billing period.']);
        }
        if ($this->sequence && $this->sequence > Course::findOrFail($this->course)->number_of_trimesters) {
            throw ValidationException::withMessages(['sequence'=>'Progression exceeds the course duration.']);
        }
        $id = DB::transaction(function () use ($fee) {
            $schedule = app(TrimesterFees::class)->schedule($this->term,$this->course);
            $rule = $this->editing ? TrimesterFeeRule::where('schedule_id',$schedule)->where('status','draft')
                ->lockForUpdate()->findOrFail($this->editing) : new TrimesterFeeRule(['created_by'=>auth()->id()]);
            $parts = $this->decision === 'set' ? $this->parts : [];
            $rule->fill(['schedule_id'=>$schedule,'fee_definition_id'=>$fee->id,'cohort_id'=>$this->cohort ?: null,
                'sequence'=>$this->sequence ?: null,'decision'=>$this->decision,'source'=>trim($this->note),
                'amount'=>$this->decision !== 'set' ? null : ($parts ? round(array_sum(array_column($parts,'amount')),2) : ($this->amount ?: null))]);
            $rule->save();
            DB::table('trimester_fee_schedule_components')->where('rule_id',$rule->id)->delete();
            foreach ($parts as $part) {
                DB::table('trimester_fee_schedule_components')->insert(['rule_id'=>$rule->id,'name'=>$part['name'],'amount'=>$part['amount']]);
            }
            if ($this->additional && (!$this->cohort || $this->editing)) {
                throw ValidationException::withMessages(['cohort'=>'Select a primary intake on a new draft to add other cohorts.']);
            }
            foreach ($this->additional as $other) {
                if ($other == $this->cohort || Trimester::findOrFail($other)->start_date > Trimester::findOrFail($this->term)->start_date) {
                    throw ValidationException::withMessages(['cohort'=>'Additional cohorts must be different and cannot begin after billing.']);
                }
                $copy = $rule->replicate();
                $copy->cohort_id = $other;
                $copy->save();
                foreach ($parts as $part) {
                    DB::table('trimester_fee_schedule_components')->insert(['rule_id'=>$copy->id,'name'=>$part['name'],'amount'=>$part['amount']]);
                }
            }
            return $rule->id;
        });
        $this->clearForm();
        $this->preview = $id;
        $this->notice = 'Draft saved. Review the scope and affected bills below.';
    }

    public function inspect(int $id): void
    {
        $this->preview = $this->rule($id)->id;
        $this->notice = '';
        $this->resetValidation();
    }

    public function approve(string $snapshot): void
    {
        DB::transaction(function () use ($snapshot) {
            $rule = TrimesterFeeRule::whereKey($this->preview)->lockForUpdate()->firstOrFail();
            $this->rule($rule->id);
            if (hash('sha256',$rule->toJson()) !== $snapshot) {
                throw ValidationException::withMessages(['schedule'=>'Draft changed. Refresh before approving.']);
            }
            app(TrimesterFees::class)->approve($rule->id);
        });
        $this->editing = null;
        $this->notice = 'Approved for missing fees. Posted bills were left unchanged.';
    }

    public function revise(int $item, string $snapshot): void
    {
        $rule = $this->rule($this->preview);
        app(TrimesterFees::class)->revise($rule->id,$item,$snapshot);
        $this->notice = "Bill #{$item} corrected. Journal and audit recorded.";
    }

    public function saveRecipients(): void
    {
        app(FeeReviewReminder::class)->save($this->recipients);
        $this->recipients = implode(', ',app(FeeReviewReminder::class)->addresses());
        $this->notice = $this->recipients ? 'Reminder recipients saved. No email sent.' : 'Reminders disabled.';
    }

    public function approveCohort(int $cohort, string $snapshot): void
    {
        $rule = $this->rule($this->preview);
        $count = app(TrimesterFees::class)->reviseCohort($rule->id,$cohort,$snapshot);
        $this->notice = "Corrected {$count} unpaid exam bills. Reopen statements for updated balances.";
    }

    public function openCourse(int $id): void
    {
        $this->course = $id;
        $this->clearForm();
    }

    public function with(): array
    {
        $service = app(TrimesterFees::class);
        $rules = $this->course && $this->term ? $service->rules($this->term,$this->course) : collect();
        $focus = $rules->firstWhere('id',$this->preview);
        $impact = $focus ? $service->impact($focus) : [];
        $selected = Trimester::find($this->term);
        $roster = $this->term && $this->course ? $service->roster($this->term,$this->course) : collect();
        return [
            'pending'=>DB::table('trimester_fee_schedules as s')->join('courses as c','s.course_id','=','c.id')
                ->leftJoin('trimester_fee_schedule_rules as r','r.schedule_id','=','s.id')
                ->where('s.trimester_id',$this->term)->where(fn ($q)=>$q->whereNull('r.id')->orWhere('r.status','draft'))
                ->selectRaw('s.course_id,c.code,count(r.id) as drafts')->groupBy('s.course_id','c.code')->get(),
            'courses'=>Course::orderBy('title')->get(), 'terms'=>Trimester::orderByDesc('start_date')->get(),
            'fees'=>FeeDefinition::where('active',true)->where('applies_once',false)
                ->whereNotIn('slug',['discount','commission','tuition_fee'])->orderBy('name')->get(),
            'rules'=>$rules,'focus'=>$focus,'impact'=>$impact,
            'batches'=>$focus ? $service->batches($focus,$impact) : [],
            'emailDraft'=>$selected ? app(FeeReviewReminder::class)->draft($selected) : null,
            'groups'=>$roster->groupBy(fn ($r)=>$r['label'].' · T'.$r['seq']),
            'components'=>$focus ? DB::table('trimester_fee_schedule_components')->where('rule_id',$focus->id)->get() : [],
        ];
    }
};
?>
<div class="card border-0 shadow-sm" x-data>
    <div class="card-body p-4">
        <h4>Trimester Fee Schedules</h4>
        <details class="border rounded p-3 mb-3" wire:ignore.self>
            <summary class="fw-semibold">30-day email reminders · recipients and preview</summary>
            @if(in_array(config('mail.default'), ['log','array'],true))
                <p class="alert alert-warning">This server uses a test or log mailer. Configure a delivery mailer before expecting email.</p>
            @endif
            <form wire:submit="saveRecipients" class="my-3">
                <label class="w-100">Recipients for all courses and trimesters
                    <textarea class="form-control mt-1" wire:model="recipients" rows="2" placeholder="finance@example.org, registrar@example.org"></textarea>
                </label>
                <p class="small text-muted">Separate addresses with commas or new lines. Each person receives a separate message. Save an empty list to turn reminders off.</p>
                <button class="btn btn-primary btn-sm" wire:loading.attr="disabled">Save recipients</button>
            </form>
            @if($emailDraft)
                <strong>{{ $emailDraft['subject'] }}</strong>
                <div class="mt-2" style="white-space:pre-line">{{ $emailDraft['body'] }}</div>
            @endif
        </details>
        <p class="text-muted">Set variable fees before billing. Drafts leave standard fees in place. Approval applies to missing charges only.</p>
        @if($pending->count())
            <div class="mb-3 small">Review for this trimester
                @foreach($pending as $todo)
                    <button class="btn btn-sm btn-light" wire:click="openCourse({{ $todo->course_id }})">{{ $todo->code }} · {{ $todo->drafts ? $todo->drafts.' draft(s)' : 'Defaults only' }}</button>
                @endforeach
            </div>
        @endif
        <div class="row g-3">
            <label class="col-md-5">Billing trimester
                <select class="form-select" wire:model.live="term">
                    @foreach($terms as $t)<option value="{{ $t->id }}">{{ $t->name }} · {{ $t->start_date->format('M Y') }} – {{ $t->end_date->format('M Y') }}</option>@endforeach
                </select>
            </label>
            <label class="col-md-7">Course
                <select class="form-select" wire:model.live="course">
                    @foreach($courses as $c)<option value="{{ $c->id }}">{{ $c->code }} · {{ $c->title }} {{ $c->level }}</option>@endforeach
                </select>
            </label>
        </div>
        <div class="d-flex flex-wrap gap-2 my-3">
            @forelse($groups as $label=>$group)
                <span class="badge bg-primary-subtle text-primary p-2">{{ $label }} · {{ $group->count() }} students</span>
            @empty <span class="text-muted">No eligible enrollments yet. You can still prepare fees.</span> @endforelse
        </div>
        @if($notice)<p class="alert alert-success" role="status">{{ $notice }}</p>@endif
        @foreach($errors->all() as $error)<div class="alert alert-danger" role="alert">{{ $error }}</div>@endforeach
        <div class="table-responsive"><table class="table align-middle">
            <thead><tr><th>Fee / source</th><th>Intake</th><th>Progression</th><th>KES</th><th>Status</th><th>Actions</th></tr></thead>
            <tbody>
            @forelse($rules as $r)
                <tr wire:key="schedule-{{ $r->id }}" class="{{ $preview == $r->id ? 'table-active' : '' }}">
                    <td><strong>#{{ $r->id }} {{ $r->definition->name }}</strong><br><small>{{ $r->source }}</small></td>
                    <td>{{ $r->cohort?->start_date?->format('M Y') ?? 'All cohorts' }}</td>
                    <td>{{ $r->sequence ? 'T'.$r->sequence : 'All' }}</td>
                    <td>{{ $r->decision==='set' ? (is_null($r->amount) ? 'Unconfirmed' : number_format($r->amount,2)) : ($r->decision==='skip' ? 'No charge' : 'Default') }}</td>
                    <td><span class="badge bg-{{ $r->status==='approved'?'success':($r->status==='draft'?'warning text-dark':'secondary') }}">{{ ucfirst($r->status) }}</span></td>
                    <td><button class="btn btn-sm btn-outline-primary" wire:click="inspect({{ $r->id }})">Preview</button>
                        <button class="btn btn-sm btn-light" x-on:click="await $wire.editRule({{ $r->id }}); $refs.editor.scrollIntoView()">{{ $r->status==='draft'?'Edit':'New version' }}</button>
                        @if($r->status==='draft')<button class="btn btn-sm btn-light" x-on:click="await $wire.editRule({{ $r->id }},true); $refs.editor.scrollIntoView()">Copy</button>@endif
                    </td>
                </tr>
            @empty <tr><td colspan="6">No schedule yet. The standard billing rules apply.</td></tr> @endforelse
            </tbody>
        </table></div>
        @if($focus)
            <section class="border rounded p-3 my-3">
                <h5>Rule #{{ $focus->id }} · {{ count($impact) }} matching enrollments</h5>
                @if(count($components))
                    <details class="mb-2"><summary>Fee breakdown</summary>
                    @foreach($components as $component)<div>{{ $component->name }} · KES {{ number_format($component->amount,2) }}</div>@endforeach
                    </details>
                @endif
                <div class="d-flex gap-2 my-2">
                    <select aria-label="Destination trimester" class="form-select w-auto" wire:model="copyTo">
                        <option value="">Later billing trimester</option>
                        @foreach($terms as $to)
                            @if($to->start_date > $terms->firstWhere('id',$term)->start_date)
                                <option value="{{ $to->id }}">{{ $to->start_date->format('M Y') }}</option>
                            @endif
                        @endforeach
                    </select>
                    <button type="button" class="btn btn-outline-secondary" wire:click="copyForward({{ $focus->id }})">Copy to draft editor</button>
                </div>
                @if($focus->status==='draft')
                    <p>Draft preview shows the proposed target before any more specific rules. Approval replaces the previous version for the same scope.</p>
                    <button class="btn btn-success mb-2" wire:loading.attr="disabled" wire:confirm="Approve this amount and scope for future billing? Existing charges will stay unchanged." wire:click="approve('{{ hash('sha256',$focus->withoutRelations()->toJson()) }}')">Approve rule</button>
                @else
                    <p>Posted bills are preserved. Verify individual exceptions before correcting unpaid charges. Finance must reconcile any payments separately.</p>
                @endif
                @foreach($batches as $cohortId => $batch)
                    <div class="p-3 my-3 rounded border bg-light" wire:key="cohort-{{ $focus->id }}-{{ $cohortId }}">
                        <strong>{{ $batch['label'] }} intake · {{ $batch['count'] }} eligible unpaid exams</strong>
                        <p class="mb-1">KES {{ number_format($batch['before'],2) }} → {{ number_format($batch['after'],2) }} · Net {{ number_format($batch['after']-$batch['before'],2) }}</p>
                        <p>Increases {{ number_format($batch['increases'],2) }} · Reductions {{ number_format($batch['decreases'],2) }}. Paid, allocated and protected items are excluded.</p>
                        <button type="button" class="btn btn-primary" wire:loading.attr="disabled"
                            wire:confirm="Approve {{ $batch['count'] }} exam corrections for {{ $batch['label'] }}? Net KES {{ number_format($batch['after']-$batch['before'],2) }}. This posts the journal differences."
                            wire:click="approveCohort({{ $cohortId }}, '{{ $batch['snapshot'] }}')">Approve cohort corrections</button>
                    </div>
                @endforeach
                <div class="table-responsive"><table class="table table-sm">
                    <thead><tr><th>Admission / enrollment</th><th>Bill</th><th>Posted</th><th>Target</th><th>Change</th><th>Review</th></tr></thead>
                    <tbody>
                    @foreach($impact as $row)
                        <tr><td>{{ $row['student'] }} · #{{ $row['enrollment'] }} · {{ $row['intake'] }}</td><td>{{ $row['item'] ?? '—' }}</td>
                        <td>{{ is_null($row['old']) ? '—' : number_format($row['old'],2) }}</td>
                        <td>{{ is_null($row['target']) ? '—' : number_format($row['target'],2) }}</td>
                        <td>{{ is_null($row['target']) ? '—' : number_format($row['target'] - ($row['old'] ?? 0),2) }}</td>
                        <td>{{ $row['state'] }}
                        @if($row['state']==='Review revision' && $focus->status==='approved')
                            <button class="btn btn-sm btn-outline-danger" wire:loading.attr="disabled"
                                wire:confirm="Confirm this unpaid bill has no individual exception. Post the displayed correction and its journal?"
                                wire:click="revise({{ $row['item'] }}, '{{ hash('sha256',json_encode($row)) }}')">Correct bill</button>
                        @endif</td></tr>
                    @endforeach
                    </tbody>
                </table></div>
            </section>
        @endif
        <form x-ref="editor" wire:submit="saveDraft" class="border-top pt-3">
            <h5>{{ $editing ? 'Edit draft #'.$editing : 'New draft' }}</h5>
            <div class="row g-3">
                <label class="col-md-4">Fee<select class="form-select" wire:model="fee">
                    @foreach($fees as $d)<option value="{{ $d->id }}">{{ $d->name }}</option>@endforeach
                </select></label>
                <label class="col-md-4">Original intake<select class="form-select" wire:model="cohort">
                    <option value="">All cohorts</option>
                    @foreach($terms as $t)<option value="{{ $t->id }}">{{ $t->start_date->format('M Y') }} · {{ $t->name }}</option>@endforeach
                </select></label>
                <label class="col-md-4">Progression<input class="form-control" type="number" min="1" placeholder="All progressions" wire:model="sequence"></label>
                @if(!$editing && $groups->count()>1)
                    <div class="col-12 small">Also create separate drafts for
                    @foreach($groups as $group)
                        @if($group->first()['cohort'])
                            <label class="ms-2"><input type="checkbox" wire:model="additional" value="{{ $group->first()['cohort'] }}"> {{ $group->first()['label'] }}</label>
                        @endif
                    @endforeach
                    </div>
                @endif
                <label class="col-md-4">Decision<select class="form-select" wire:model.live="decision">
                    <option value="set">Set amount</option><option value="skip">Do not charge</option><option value="default">Use standard billing</option>
                </select></label>
                @if($decision==='set' && !$parts)
                    <label class="col-md-3">KES<input class="form-control" type="number" min="0.01" step=".01" wire:model="amount" placeholder="Unconfirmed"></label>
                @endif
                <label class="col-md-5">Source or reason<input required class="form-control" maxlength="190" wire:model="note"></label>
            </div>
            @if($decision==='set')
                @foreach($parts as $i=>$part)
                    <div class="d-flex gap-2 mt-2" wire:key="part-{{ $i }}">
                        <input class="form-control" aria-label="Component" placeholder="Unit or module" required wire:model="parts.{{ $i }}.name">
                        <input class="form-control" aria-label="Component KES" type="number" required min=".01" step=".01" wire:model.live.debounce.400ms="parts.{{ $i }}.amount">
                        <button type="button" class="btn btn-outline-secondary" wire:click="removePart({{ $i }})">Remove</button>
                    </div>
                @endforeach
                <button type="button" class="btn btn-link my-2" wire:click="addPart">+ Add unit or module</button>
                @if($parts)Calculated total · KES {{ number_format(collect($parts)->sum(fn ($p)=>(float)$p['amount']),2) }}@endif
            @endif
            <div class="mt-3"><button class="btn btn-primary" wire:loading.attr="disabled">Save draft</button>
                <button type="button" class="btn btn-light" wire:click="clearForm">Clear</button></div>
        </form>
    </div>
</div>
