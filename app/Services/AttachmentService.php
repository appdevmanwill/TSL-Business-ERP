<?php

namespace App\Services;

use App\Models\Attachment;
use DomainException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class AttachmentService
{
    public function store(int $company, Model $model, UploadedFile $file, ?int $user = null): Attachment
    {
        if ((int) $model->getAttribute('company_id') !== $company) {
            throw new DomainException('Attachment parent must belong to the active company.');
        }
        validator(['file' => $file], ['file' => 'required|file|max:10240|mimes:pdf,jpg,jpeg,png,webp,txt,csv,xlsx,xls,docx'])->validate();
        $mime = $file->getMimeType();
        if (! in_array($mime, ['application/pdf', 'image/jpeg', 'image/png', 'image/webp', 'text/plain', 'text/csv',
            'application/vnd.ms-excel', 'application/x-ole-storage', 'application/CDFV2',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'], true)) {
            throw ValidationException::withMessages(['file' => 'This attachment format is not supported.']);
        }
        $path = $file->store("companies/{$company}/attachments", 'local');
        if (! $path) {
            throw new \RuntimeException('The attachment could not be stored.');
        }
        $originalName = basename(str_replace('\\', '/', $file->getClientOriginalName()));
        $originalName = preg_replace('/[\\x00-\\x1f\\x7f]/u', '', $originalName) ?: 'attachment';
        try {
            return Attachment::create(['company_id' => $company, 'attachable_type' => get_class($model),
                'attachable_id' => $model->getKey(), 'disk' => 'local', 'path' => $path,
                'original_name' => mb_substr($originalName, 0, 200),
                'mime_type' => $mime, 'size' => $file->getSize(), 'sha256' => hash_file('sha256', $file->getRealPath()), 'uploaded_by' => $user]);
        } catch (\Throwable $exception) {
            Storage::disk('local')->delete($path);
            throw $exception;
        }
    }

    public function delete(Attachment $attachment): void
    {
        // Financial evidence is retained; deletion requires a separate authorized retention process.
        throw new DomainException('Financial evidence attachments cannot be deleted through this service.');
    }
}
