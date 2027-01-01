@php
    $entry = $entry ?? null;
    $businessEntity = $businessEntity ?? $entry?->businessEntity;
    $documents = $entry?->relationLoaded('attachmentDocuments')
        ? $entry->attachmentDocuments->filter(fn ($document) => $document->hasFile())
        : ($entry?->attachmentDocuments()->whereNotNull('path')->get() ?? collect());
    $canMutate = (bool) ($canMutate ?? false);
    $showDropzone = (bool) ($showDropzone ?? $canMutate);
    $showRemove = (bool) ($showRemove ?? $canMutate);
@endphp

<div class="space-y-3" data-journal-attachments>
    <div>
        <h2 class="text-sm font-semibold text-gray-800 dark:text-gray-200">Files</h2>
        <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">Attach up to 10 supporting files. They are stored in Documents under Journal attachments.</p>
    </div>

    @if($documents->isNotEmpty() && $businessEntity)
        <div class="space-y-2">
            @foreach ($documents as $document)
                @include('partials.document-attachment-row', [
                    'businessEntity' => $businessEntity,
                    'document' => $document,
                    'showRemove' => $showRemove,
                    'removeInputName' => 'remove_attachments[]',
                ])
            @endforeach
        </div>
    @endif

    @if($showDropzone)
        @include('partials.attachment-dropzone', [
            'inputName' => 'attachments[]',
            'inputId' => 'journal_attachments',
            'zoneId' => 'journal-attachment-dropzone',
            'previewId' => 'journal-attachment-pending',
        ])
        @error('attachments')
            <p class="text-xs text-rose-600">{{ $message }}</p>
        @enderror
        @error('attachments.*')
            <p class="text-xs text-rose-600">{{ $message }}</p>
        @enderror
    @elseif($documents->isEmpty())
        <p class="text-sm text-gray-500">No files attached.</p>
    @endif
</div>
