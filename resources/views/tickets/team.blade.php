<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap justify-between items-center gap-2">
            <div class="flex items-center gap-3">
                <h2 class="font-semibold text-xl leading-tight">
                    {{ __('Team Tickets') }}
                </h2>
                <span id="totalTicketsBadge"
                    class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-semibold bg-blue-100 text-blue-800">
                    {{ $totalTickets }} {{ \Illuminate\Support\Str::plural('ticket', $totalTickets) }}
                </span>
            </div>
            <span class="text-sm text-gray-600">
                <i class="fas fa-building mr-1"></i>
                Staff in {{ Auth::user()->department->name ?? 'No Department' }}
            </span>
        </div>
    </x-slot>

    <div class="py-4">
        <div class="w-full px-3 sm:px-6">
            <!-- Filter Section -->
            <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg mb-6">
                <div class="p-6 border-b border-gray-200">
                    <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-4 items-end">
                        <div>
                            <label for="searchInput" class="block text-sm font-medium text-gray-700 mb-2">
                                Search Tickets
                            </label>
                            <input type="text" name="search" id="searchInput" value="{{ request('search') }}"
                                class="w-full rounded-md border-gray-300 shadow-sm focus:border-blue-500 focus:ring-blue-500"
                                placeholder="Title, ticket #, or staff name...">
                        </div>

                        <div>
                            <label for="staffFilter" class="block text-sm font-medium text-gray-700 mb-2">
                                Filter by Staff
                            </label>
                            <select name="requester_id" id="staffFilter"
                                class="w-full rounded-md border-gray-300 shadow-sm focus:border-blue-500 focus:ring-blue-500">
                                <option value="">All Staff Members</option>
                                @foreach ($staffMembers as $staff)
                                    <option value="{{ $staff->id }}"
                                        {{ request('requester_id') == $staff->id ? 'selected' : '' }}>
                                        {{ $staff->name }}
                                    </option>
                                @endforeach
                            </select>
                        </div>

                        <div>
                            <label for="departmentFilter" class="block text-sm font-medium text-gray-700 mb-2">
                                Filter by Target Department
                            </label>
                            <select name="department_id" id="departmentFilter"
                                class="w-full rounded-md border-gray-300 shadow-sm focus:border-blue-500 focus:ring-blue-500">
                                <option value="">All Target Departments</option>
                                @foreach ($departments as $dept)
                                    <option value="{{ $dept->id }}"
                                        {{ request('department_id') == $dept->id ? 'selected' : '' }}>
                                        {{ $dept->name }}
                                    </option>
                                @endforeach
                            </select>
                        </div>

                        <div>
                            <label for="statusFilter" class="block text-sm font-medium text-gray-700 mb-2">
                                Filter by Status
                            </label>
                            <div class="flex gap-2">
                                <select name="status" id="statusFilter"
                                    class="w-full rounded-md border-gray-300 shadow-sm focus:border-blue-500 focus:ring-blue-500">
                                    <option value="">All Statuses</option>
                                    @foreach ($statuses as $status)
                                        <option value="{{ $status->name }}"
                                            {{ request('status') == $status->name ? 'selected' : '' }}>
                                            {{ $status->name }}
                                        </option>
                                    @endforeach
                                </select>
                                <button type="button" id="clearFiltersBtn"
                                    class="px-3 py-2 bg-gray-500 hover:bg-gray-600 text-white text-sm font-medium rounded-md transition-colors duration-200 whitespace-nowrap {{ request('search') || request('requester_id') || request('department_id') || request('status') ? '' : 'hidden' }}">
                                    <i class="fas fa-times"></i>
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Grouped Tickets Container -->
            <div id="teamTicketsContainer">
                @include('tickets.partials.team-tickets-grouped')
            </div>
        </div>
    </div>

    <script>
        document.addEventListener('DOMContentLoaded', function() {
            const searchInput = document.getElementById('searchInput');
            const staffFilter = document.getElementById('staffFilter');
            const departmentFilter = document.getElementById('departmentFilter');
            const statusFilter = document.getElementById('statusFilter');
            const clearBtn = document.getElementById('clearFiltersBtn');
            const container = document.getElementById('teamTicketsContainer');
            const totalBadge = document.getElementById('totalTicketsBadge');

            function updateClearButton() {
                const hasFilters = searchInput.value || staffFilter.value || departmentFilter.value || statusFilter.value;
                clearBtn.classList.toggle('hidden', !hasFilters);
            }

            function fetchTickets() {
                updateClearButton();

                const params = new URLSearchParams({ ajax: '1' });
                if (searchInput.value) params.append('search', searchInput.value);
                if (staffFilter.value) params.append('requester_id', staffFilter.value);
                if (departmentFilter.value) params.append('department_id', departmentFilter.value);
                if (statusFilter.value) params.append('status', statusFilter.value);

                fetch(`{{ route('tickets.team') }}?${params.toString()}`, {
                        headers: {
                            'X-Requested-With': 'XMLHttpRequest',
                            'Accept': 'application/json'
                        }
                    })
                    .then(response => response.json())
                    .then(data => {
                        container.innerHTML = data.html;
                        if (typeof data.total === 'number') {
                            totalBadge.textContent = `${data.total} ${data.total === 1 ? 'ticket' : 'tickets'}`;
                        }
                    })
                    .catch(error => console.error('Error fetching team tickets:', error));
            }

            // Collapsible department group headers (event delegation so it persists after AJAX)
            container.addEventListener('click', function(e) {
                const toggleBtn = e.target.closest('[data-dept-toggle]');
                if (!toggleBtn) return;

                const targetId = toggleBtn.getAttribute('data-dept-toggle');
                const body = document.getElementById(targetId);
                const icon = toggleBtn.querySelector('[data-dept-chevron]');
                if (!body) return;

                const isHidden = body.classList.toggle('hidden');
                if (icon) {
                    icon.style.transform = isHidden ? 'rotate(-90deg)' : 'rotate(0deg)';
                }
            });

            let searchTimeout;
            searchInput.addEventListener('input', function() {
                clearTimeout(searchTimeout);
                searchTimeout = setTimeout(fetchTickets, 500);
            });

            staffFilter.addEventListener('change', fetchTickets);
            departmentFilter.addEventListener('change', fetchTickets);
            statusFilter.addEventListener('change', fetchTickets);

            clearBtn.addEventListener('click', function() {
                searchInput.value = '';
                staffFilter.value = '';
                departmentFilter.value = '';
                statusFilter.value = '';
                fetchTickets();
            });
        });
    </script>
</x-app-layout>
