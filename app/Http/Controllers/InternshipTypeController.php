<?php

namespace App\Http\Controllers;

use App\Actions\ManageInternshipType;
use App\Http\Requests\StoreInternshipTypeRequest;
use App\Http\Requests\UpdateInternshipTypeRequest;
use App\Models\InternshipType;
use Illuminate\Http\RedirectResponse;

class InternshipTypeController extends Controller
{
    public function __construct(private ManageInternshipType $manageInternshipType) {}

    public function store(StoreInternshipTypeRequest $request): RedirectResponse
    {
        $internshipType = $this->manageInternshipType->handle($request->user(), null, 'create', $request->validated());

        return redirect()->route('internship-types.show', $internshipType)->with('status', 'Tipo de estágio cadastrado com sucesso.');
    }

    public function update(UpdateInternshipTypeRequest $request, InternshipType $internshipType): RedirectResponse
    {
        $this->manageInternshipType->handle($request->user(), $internshipType, 'update', $request->validated());

        return redirect()->route('internship-types.show', $internshipType)->with('status', 'Tipo de estágio atualizado com sucesso.');
    }
}
