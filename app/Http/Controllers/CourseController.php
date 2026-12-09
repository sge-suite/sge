<?php

namespace App\Http\Controllers;

use App\Actions\ManageCourse;
use App\Http\Requests\StoreCourseRequest;
use App\Http\Requests\UpdateCourseRequest;
use App\Models\Course;
use Illuminate\Http\RedirectResponse;

class CourseController extends Controller
{
    public function __construct(private ManageCourse $manageCourse) {}

    public function store(StoreCourseRequest $request): RedirectResponse
    {
        $course = $this->manageCourse->handle($request->user(), null, 'create', $request->validated());

        return redirect()->route('courses.show', $course)->with('status', 'Curso cadastrado com sucesso.');
    }

    public function update(UpdateCourseRequest $request, Course $course): RedirectResponse
    {
        $this->manageCourse->handle($request->user(), $course, 'update', $request->validated());

        return redirect()->route('courses.show', $course)->with('status', 'Curso atualizado com sucesso.');
    }
}
