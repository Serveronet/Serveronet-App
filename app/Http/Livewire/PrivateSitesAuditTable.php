<?php

namespace App\Http\Livewire;

use App\Models\AuditLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Livewire\Attributes\On;
use PowerComponents\LivewirePowerGrid\Button;
use PowerComponents\LivewirePowerGrid\Column;
use PowerComponents\LivewirePowerGrid\Facades\Filter;
use PowerComponents\LivewirePowerGrid\Facades\PowerGrid;
use PowerComponents\LivewirePowerGrid\PowerGridComponent;
use PowerComponents\LivewirePowerGrid\PowerGridFields;

/* Private Sites audit & rejection log grid (clear / reload / autoreload). */
final class PrivateSitesAuditTable extends PowerGridComponent
{
    public string $tableName = 'private_sites_audit';

    public ?string $site_id = null;

    public function setUp(): array
    {
        $this->showCheckBox();

        return [
            PowerGrid::header()
                ->showSearchInput(),
            PowerGrid::footer()
                ->showPerPage()
                ->showRecordCount(),
        ];
    }

    public function datasource(): Builder
    {
        $builder = AuditLog::query();

        if ($this->site_id) {
            $builder->where('site_id', $this->site_id);
        }

        return $builder;
    }

    protected function scopedIds(): array
    {
        return AuditLog::query()
            ->when($this->site_id, fn ($q) => $q->where('site_id', $this->site_id))
            ->pluck('id')
            ->all();
    }

    public function fields(): PowerGridFields
    {
        return PowerGrid::fields()
            ->add('id')
            ->add('site_id')
            ->add('event', fn (AuditLog $model) => e($model->event))
            ->add('visitor_id', fn (AuditLog $model) => e($model->visitor_id))
            ->add('client_address', fn (AuditLog $model) => e($model->client_address))
            ->add('success', fn (AuditLog $model) => e(tfyn((bool) $model->success)))
            ->add('details_json', fn (AuditLog $model) => e(\Illuminate\Support\Str::limit((string) $model->details_json, 160)))
            ->add('created_at_formatted', fn (AuditLog $model) => $model->created_at
                ? Carbon::parse($model->created_at)->format('d/m/Y H:i:s') : '');
    }

    public function columns(): array
    {
        return [
            Column::make('Id', 'id')->sortable(),
            Column::make('When', 'created_at_formatted', 'created_at')->sortable(),
            Column::make('Site', 'site_id')
                ->searchable()
                ->sortable(),
            Column::make('Event', 'event')
                ->searchable()
                ->sortable(),
            Column::make('Visitor', 'visitor_id')
                ->searchable(),
            Column::make('Address', 'client_address')
                ->searchable(),
            Column::make('Success', 'success'),
            Column::make('Details', 'details_json')
                ->searchable(),
        ];
    }

    public function filters(): array
    {
        return [
            Filter::inputText('event')->operators(['contains']),
            Filter::inputText('site_id')->operators(['contains']),
            Filter::datetimepicker('created_at'),
        ];
    }

    public function header(): array
    {
        return [
            Button::add('reload')
                ->slot('🔄')
                ->class('btn btn-outline-secondary')
                ->tooltip('Reload')
                ->dispatch('pg:eventRefresh-'.$this->tableName, []),

            Button::add('bulk-delete')
                ->slot('🗑')
                ->class('btn btn-outline-secondary')
                ->tooltip('Delete selected')
                ->dispatch('auditBulkDelete', []),

            Button::add('clear-all')
                ->slot('🧹')
                ->class('btn btn-outline-secondary')
                ->tooltip('Clear log')
                ->dispatch('auditClearAll', []),
        ];
    }

    #[On('auditBulkDelete')]
    public function bulkDelete(): void
    {
        if (count($this->checkboxValues) === 0) {
            return;
        }

        AuditLog::whereIn('id', $this->checkboxValues)->delete();
        $this->checkboxValues = [];
        $this->dispatch('pg:eventRefresh-'.$this->tableName);
    }

    #[On('auditClearAll')]
    public function clearAll(): void
    {
        AuditLog::whereIn('id', $this->scopedIds())->delete();
        $this->checkboxValues = [];
        $this->dispatch('pg:eventRefresh-'.$this->tableName);
    }
}
