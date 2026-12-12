@props(['internship', 'showComponents' => false])

@php($rules = $internship->internship_type_snapshot['rules'] ?? [])
@if ($showComponents)
    @php($supervisorWeight = $rules['supervisor_evaluation_weight'] ?? null)
    @php($reportWeight = $rules['report_weight'] ?? null)
    @php($presentationWeight = $rules['presentation_weight'] ?? null)
    <flux:text size="sm">Supervisor: {{ in_array($supervisorWeight, [0, '0'], true) ? 'Dispensado (peso 0)' : ($internship->supervisor_grade ?? 'Pendente').' / '.($supervisorWeight ?? '—') }}</flux:text>
    <flux:text size="sm">Relatório: {{ in_array($reportWeight, [0, '0'], true) ? 'Dispensado (peso 0)' : ($internship->report_grade ?? 'Pendente').' / '.($reportWeight ?? '—') }}</flux:text>
    <flux:text size="sm">Apresentação: {{ in_array($presentationWeight, [0, '0'], true) ? 'Dispensado (peso 0)' : ($internship->presentation_grade ?? 'Pendente').' / '.($presentationWeight ?? '—') }}</flux:text>
@endif
<flux:text size="sm">Consolidada: {{ $internship->consolidated_grade ?? 'Pendente' }} / 10</flux:text>
