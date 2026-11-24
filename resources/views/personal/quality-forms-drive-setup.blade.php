@extends('layouts/contentNavbarLayout')

@section('title', 'Quality Forms Drive Setup')

@section('content')
    <div class="card">
        <div class="card-body">
            <h4>Quality Forms Drive Setup</h4>
            <p>Signed in to Google as {{ $email }}. In Picker, click the destination folder row once, then click Select.</p>
            <div class="d-flex flex-wrap gap-2">
                <button type="button" class="btn btn-primary" id="choose-drive-folder" disabled>Choose destination folder</button>
                <button type="button" class="btn btn-outline-primary" id="verify-drive-folder">Verify folder access</button>
                <a class="btn btn-outline-secondary" href="https://drive.google.com/drive/folders/{{ config('quality_forms.drive.folder_id') }}"
                    target="_blank" rel="noopener noreferrer">Open destination in Drive</a>
            </div>
            <p class="mt-3 mb-0" id="drive-setup-status" role="status">Loading Google Picker…</p>
        </div>
    </div>
@endsection

@section('page-script')
    <script defer src="https://apis.google.com/js/api.js"></script>
    <script>
        document.addEventListener('DOMContentLoaded', () => {
            const button = document.getElementById('choose-drive-folder');
            const verify = document.getElementById('verify-drive-folder');
            const status = document.getElementById('drive-setup-status');
            const destination = @js((string) config('quality_forms.drive.folder_id'));
            let pickerReady = false;

            const approve = async (resourceKey = null) => {
                if (verify.disabled) return;
                button.disabled = true;
                verify.disabled = true;
                status.textContent = 'Checking upload permission…';
                try {
                    const response = await fetch(@js(route('quality-forms.drive-setup.approve')), {
                        method: 'POST',
                        headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': @js(csrf_token()) },
                        body: JSON.stringify({ folder: destination, resource_key: resourceKey }),
                    });
                    const result = await response.json();
                    if (!response.ok) throw new Error(result.message || 'Upload permission could not be verified.');
                    status.textContent = result.message;
                } catch (error) {
                    status.textContent = error.message || 'Upload permission could not be verified.';
                    button.disabled = !pickerReady;
                    verify.disabled = false;
                }
            };

            verify.addEventListener('click', () => approve());
            if (!window.gapi) {
                status.textContent = 'Google Picker could not load. You can still verify previously granted access.';
                return;
            }

            gapi.load('picker', () => {
                pickerReady = true;
                if (!verify.disabled) {
                    button.disabled = false;
                    if (status.textContent.startsWith('Loading')) status.textContent = '';
                }
                button.addEventListener('click', () => {
                    const view = new google.picker.DocsView(google.picker.ViewId.FOLDERS)
                        .setIncludeFolders(true)
                        .setSelectFolderEnabled(true)
                        .setFileIds(destination)
                        .setMode(google.picker.DocsViewMode.LIST);
                    new google.picker.PickerBuilder()
                        .addView(view)
                        .setOAuthToken(@js($accessToken))
                        .setDeveloperKey(@js(config('quality_forms.drive.picker_key')))
                        .setAppId(@js((string) config('quality_forms.drive.project_number')))
                        .setOrigin(window.location.origin)
                        .setCallback(data => {
                            const action = data[google.picker.Response.ACTION];
                            if (action === google.picker.Action.ERROR) {
                                status.textContent = 'Google Picker reported an error. If you selected the folder, try Verify folder access.';
                                return;
                            }
                            if (action !== google.picker.Action.PICKED) return;
                            const chosen = data[google.picker.Response.DOCUMENTS]?.[0];
                            if (chosen?.[google.picker.Document.ID] !== destination) {
                                status.textContent = 'That is a different folder. Select the configured Quality Forms folder.';
                                return;
                            }
                            approve(chosen.resourceKey ?? null);
                        })
                        .build()
                        .setVisible(true);
                });
            });
        });
    </script>
@endsection
