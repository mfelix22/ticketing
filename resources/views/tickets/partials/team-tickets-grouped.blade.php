@if ($groupedTickets->count() > 0)
    <!-- Department Summary Strip -->
    <div class="flex flex-wrap gap-2 mb-4">
        @foreach ($groupedTickets as $deptName => $deptTickets)
            @php
                $slug = 'dept-group-' . \Illuminate\Support\Str::slug($deptName);
            @endphp
            <a href="#{{ $slug }}"
                class="inline-flex items-center gap-2 px-3 py-1.5 bg-white border border-gray-200 hover:border-blue-400 hover:bg-blue-50 rounded-lg shadow-sm text-sm font-medium text-gray-700 transition-colors">
                <i class="fas fa-building text-blue-600 text-xs"></i>
                <span>{{ $deptName }}</span>
                <span class="inline-flex items-center justify-center px-2 py-0.5 text-xs font-bold rounded-full bg-blue-100 text-blue-800">
                    {{ $deptTickets->count() }}
                </span>
            </a>
        @endforeach
    </div>

    <!-- Grouped Cards by Target Department -->
    <div class="space-y-6">
        @foreach ($groupedTickets as $deptName => $deptTickets)
            @php
                $slug = 'dept-group-' . \Illuminate\Support\Str::slug($deptName);
                $bodyId = $slug . '-body';
                $openCount = $deptTickets->filter(fn($t) => in_array($t->status?->name, ['Open', 'Pending Manager Approval', 'Pending GM Approval', 'Pending Approval']))->count();
                $inProgressCount = $deptTickets->filter(fn($t) => $t->status?->name === 'In Progress')->count();
                $completedCount = $deptTickets->filter(fn($t) => in_array($t->status?->name, ['Completed', 'Closed']))->count();
            @endphp

            <div id="{{ $slug }}" class="bg-white overflow-hidden shadow-sm sm:rounded-lg border border-gray-200">
                <!-- Group Header -->
                <button type="button" data-dept-toggle="{{ $bodyId }}"
                    class="w-full px-6 py-4 bg-gray-50 hover:bg-gray-100 border-b border-gray-200 flex flex-wrap items-center justify-between gap-3 text-left transition-colors">
                    <div class="flex items-center gap-3">
                        <i class="fas fa-chevron-down text-gray-500 text-sm transition-transform duration-200"
                            data-dept-chevron></i>
                        <i class="fas fa-building text-blue-600"></i>
                        <h3 class="text-base font-semibold text-gray-900">
                            Sent to: {{ $deptName }}
                        </h3>
                        <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-bold bg-blue-100 text-blue-800">
                            {{ $deptTickets->count() }} {{ \Illuminate\Support\Str::plural('ticket', $deptTickets->count()) }}
                        </span>
                    </div>
                    <div class="flex flex-wrap items-center gap-2 text-xs">
                        @if ($openCount > 0)
                            <span class="px-2 py-0.5 rounded-full bg-blue-50 text-blue-700 font-medium">
                                Open / Pending: {{ $openCount }}
                            </span>
                        @endif
                        @if ($inProgressCount > 0)
                            <span class="px-2 py-0.5 rounded-full bg-yellow-50 text-yellow-800 font-medium">
                                In Progress: {{ $inProgressCount }}
                            </span>
                        @endif
                        @if ($completedCount > 0)
                            <span class="px-2 py-0.5 rounded-full bg-green-50 text-green-700 font-medium">
                                Completed: {{ $completedCount }}
                            </span>
                        @endif
                    </div>
                </button>

                <!-- Group Table -->
                <div id="{{ $bodyId }}" class="overflow-x-auto">
                    <table class="w-full min-w-[980px] table-fixed divide-y divide-gray-200">
                        <thead class="bg-gray-50">
                            <tr>
                                <th class="w-32 px-2.5 py-2.5 text-left text-xs font-medium text-gray-700 uppercase tracking-wider">ID</th>
                                <th class="px-2.5 py-2.5 text-left text-xs font-medium text-gray-700 uppercase tracking-wider">Title</th>
                                <th class="w-36 px-2.5 py-2.5 text-left text-xs font-medium text-gray-700 uppercase tracking-wider">Staff / Requester</th>
                                <th class="w-28 px-2.5 py-2.5 text-left text-xs font-medium text-gray-700 uppercase tracking-wider">Type</th>
                                <th class="w-24 px-2.5 py-2.5 text-left text-xs font-medium text-gray-700 uppercase tracking-wider">Priority</th>
                                <th class="w-36 px-2.5 py-2.5 text-left text-xs font-medium text-gray-700 uppercase tracking-wider">Status</th>
                                <th class="w-32 px-2.5 py-2.5 text-left text-xs font-medium text-gray-700 uppercase tracking-wider">Due Date</th>
                                <th class="w-28 px-2.5 py-2.5 text-left text-xs font-medium text-gray-700 uppercase tracking-wider">Created</th>
                                <th class="w-24 px-2.5 py-2.5 text-left text-xs font-medium text-gray-700 uppercase tracking-wider">Actions</th>
                            </tr>
                        </thead>
                        <tbody class="bg-white divide-y divide-gray-200">
                            @foreach ($deptTickets as $ticket)
                                @php
                                    $statusName = $ticket->status->name ?? 'Open';
                                    $isFinished = in_array($statusName, ['Completed', 'Closed', 'Cancelled', 'Cancelled by PIC', 'Cancelled by User']);
                                    $isOverdue = !$isFinished && $ticket->due_date && $ticket->due_date->isPast();
                                    $priorityName = $ticket->priority->name ?? '-';
                                    $priorityClass = match ($priorityName) {
                                        'Urgent' => 'bg-red-100 text-red-800',
                                        'High' => 'bg-orange-100 text-orange-800',
                                        'Medium' => 'bg-yellow-100 text-yellow-800',
                                        default => 'bg-gray-100 text-gray-800',
                                    };
                                    $statusClass = match ($statusName) {
                                        'Open' => 'bg-blue-100 text-blue-800',
                                        'In Progress' => 'bg-yellow-100 text-yellow-800',
                                        'Completed', 'Closed' => 'bg-green-100 text-green-800',
                                        'Pending Manager Approval', 'Pending GM Approval', 'Pending Approval' => 'bg-purple-100 text-purple-800',
                                        'Cancelled', 'Cancelled by PIC', 'Cancelled by User', 'Pending Cancellation' => 'bg-red-100 text-red-800',
                                        default => 'bg-gray-100 text-gray-800',
                                    };
                                @endphp
                                <tr class="hover:bg-gray-50 transition-colors">
                                    <td class="px-2.5 py-2.5 whitespace-nowrap text-sm font-medium text-gray-900">
                                        {{ $ticket->request_number }}
                                    </td>
                                    <td class="px-2.5 py-2.5 text-sm">
                                        <div class="flex items-start flex-wrap gap-1 break-words">
                                            <a href="{{ route('tickets.show', $ticket) }}"
                                                class="text-blue-600 hover:text-blue-900 font-medium leading-snug break-words">
                                                {{ $ticket->title }}
                                            </a>
                                            @if (($ticket->attachments_count ?? 0) > 0)
                                                <i class="fas fa-paperclip text-gray-400 text-xs ml-1 mt-0.5"
                                                    title="{{ $ticket->attachments_count }} attachment(s)"></i>
                                            @endif
                                            @if ($isOverdue)
                                                <span
                                                    class="inline-flex items-center px-2 py-0.5 text-xs font-bold rounded bg-red-100 text-red-800">
                                                    OVERDUE
                                                </span>
                                            @endif
                                        </div>
                                    </td>
                                    <td class="px-2.5 py-2.5 text-sm text-gray-700">
                                        <div class="flex items-center min-w-0">
                                            <i class="fas fa-user-circle text-gray-400 mr-1.5 text-xs flex-shrink-0"></i>
                                            <span class="truncate">{{ $ticket->requester->name ?? 'Unknown' }}</span>
                                        </div>
                                    </td>
                                    <td class="px-2.5 py-2.5 text-sm text-gray-600 break-words">
                                        {{ $ticket->requestType->name ?? '-' }}
                                    </td>
                                    <td class="px-2.5 py-2.5 whitespace-nowrap">
                                        <span class="inline-flex px-2 py-0.5 text-xs font-semibold rounded-full {{ $priorityClass }}">
                                            {{ $priorityName }}
                                        </span>
                                    </td>
                                    <td class="px-2.5 py-2.5">
                                        <span class="inline-flex px-2 py-0.5 text-xs font-semibold rounded-full {{ $statusClass }}">
                                            {{ $statusName }}
                                        </span>
                                    </td>
                                    <td class="px-2.5 py-2.5 text-sm">
                                        @if ($isFinished)
                                            <span class="text-green-600 text-xs font-medium">
                                                <i class="fas fa-check-circle mr-1"></i>Finished
                                            </span>
                                        @elseif ($ticket->due_date)
                                            <div class="flex flex-col">
                                                <span class="font-medium whitespace-nowrap {{ $isOverdue ? 'text-red-600' : 'text-gray-900' }}">
                                                    {{ $ticket->due_date->format('M d, Y') }}
                                                </span>
                                                <span class="text-xs {{ $isOverdue ? 'text-red-500 font-semibold' : 'text-gray-500' }}">
                                                    {{ $ticket->due_date->diffForHumans() }}
                                                </span>
                                            </div>
                                        @else
                                            <span class="text-gray-400 text-xs">Not set</span>
                                        @endif
                                    </td>
                                    <td class="px-2.5 py-2.5 whitespace-nowrap text-sm text-gray-600">
                                        {{ $ticket->created_at->format('M d, Y') }}
                                    </td>
                                    <td class="px-2.5 py-2.5 whitespace-nowrap">
                                        <a href="{{ route('tickets.show', $ticket) }}"
                                            class="inline-flex items-center justify-center px-2.5 py-1 bg-blue-600 hover:bg-blue-700 text-white text-xs font-medium rounded transition-colors duration-200">
                                            <i class="fas fa-eye mr-1"></i>View
                                        </a>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endforeach
    </div>
@else
    <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg px-6 py-12 text-center">
        <i class="fas fa-inbox text-gray-300 text-4xl mb-3"></i>
        <h3 class="text-sm font-medium text-gray-900">No team tickets found</h3>
        <p class="mt-1 text-sm text-gray-600">
            No tickets created by staff in your department match the current filters.
        </p>
    </div>
@endif
