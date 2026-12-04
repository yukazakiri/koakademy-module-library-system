<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Http\Requests\Administrators;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\LibrarySystem\Models\Book;

final class LibraryBookIdentifierSuggestionsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', Book::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'field' => ['required', 'string', Rule::in(['isbn', 'call_number'])],
            'search' => ['nullable', 'string', 'max:255'],
        ];
    }
}
