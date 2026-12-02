@extends('statamic::layout')
@section('title', 'Search Service Setup')

@section('content')
    <ui-header title="Setup" icon="magnifying-glass">
        @can('manage search-service setup')
            @if ($connected)
                <template #actions>
                    <form method="POST" action="{{ cp_route('search-service.setup.export') }}">
                        @csrf
                        <button type="submit" class="inline-flex items-center justify-center rounded-md bg-blue-600 px-3 py-2 text-sm font-medium text-white hover:bg-blue-700 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:ring-offset-2">Export current setup</button>
                    </form>
                </template>
            @endif
        @endcan
    </ui-header>

    @if (! $connected)
        <ui-card>
            <p>Set the service URL and API key before exporting or importing.</p>
        </ui-card>
    @else
        <ui-card>
            <p class="text-sm text-gray-500">
                An export writes what this environment holds on the service: field configuration,
                the pipeline, the site context and any journeys. It never writes the API key, the
                site name or the base URL. Commit the file, then import it on another environment.
            </p>
            <p class="mt-2 text-sm text-gray-500" v-pre>Connected to {{ $url }}</p>
            <p class="mt-2 text-sm text-gray-500" v-pre>Files live in {{ $directory }}</p>
        </ui-card>

        <ui-card class="mt-4">
            <ui-heading text="Exported setups" class="mb-3"></ui-heading>

            @if ($files === [])
                <p class="text-sm text-gray-500">Nothing exported yet.</p>
            @else
                <div class="divide-y divide-gray-200 dark:divide-gray-800">
                    @foreach ($files as $file)
                        <div class="flex flex-wrap items-center justify-between gap-4 py-3">
                            <div>
                                <div class="font-medium" v-pre>{{ $file['taken'] }}</div>
                                <div class="text-xs text-gray-500" v-pre>{{ $file['name'] }}</div>
                            </div>

                            <div class="text-sm text-gray-500" v-pre>
                                @foreach ($file['summary'] as $part => $count)
                                    {{ $count }} {{ $part }}@if (! $loop->last), @endif
                                @endforeach
                            </div>

                            @can('manage search-service setup')
                                <form method="POST" action="{{ cp_route('search-service.setup.import') }}"
                                      data-confirm="Replace the setup on {{ $url }} with this file?"
                                      onsubmit="return confirm(this.dataset.confirm)"
                                      class="flex items-center gap-3">
                                    @csrf
                                    <input type="hidden" name="file" value="{{ $file['name'] }}">
                                    @if ($canQueue)
                                        <label class="flex items-center gap-2 text-xs text-gray-500">
                                            <input type="checkbox" name="reindex" value="1">
                                            Reindex after
                                        </label>
                                    @endif
                                    <button type="submit" class="inline-flex items-center justify-center rounded-md border border-gray-300 bg-white px-3 py-2 text-sm font-medium text-gray-800 hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:ring-offset-2 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-100 dark:hover:bg-gray-800">Import</button>
                                </form>
                            @endcan
                        </div>
                    @endforeach
                </div>

                <p class="mt-3 text-xs text-gray-500">
                    Importing replaces the field configuration, pipeline, context and journeys on the
                    service this environment points at.
                    @if ($canQueue)
                        Tick "reindex after" to rebuild the index once the setup is in.
                    @else
                        This environment has no queue worker, so rebuild the index afterwards with
                        <code>php please search-service:sync</code>.
                    @endif
                </p>
            @endif
        </ui-card>
    @endif
@endsection
