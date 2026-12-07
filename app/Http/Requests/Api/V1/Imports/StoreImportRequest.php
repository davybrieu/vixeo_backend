<?php

namespace App\Http\Requests\Api\V1\Imports;

use App\Services\Imports\ImportReader;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreImportRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            /** The app the file comes from: letterboxd, trakt, tvtime, simkl, betaseries, refract, imdb or other. */
            'source' => ['required', 'string', Rule::in(ImportReader::SOURCES)],
            /** Its export: a ZIP, CSV or JSON file (100 MB at most). */
            'file' => ['required', 'file', 'max:102400', 'mimes:zip,csv,txt,json,tsv'],
        ];
    }
}
