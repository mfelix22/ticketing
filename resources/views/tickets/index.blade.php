<x-app-layout>
    <x-slot name="header">
        <div class="flex justify-between items-center">
            <h2 class="font-semibold text-xl leading-tight">
                {{ __('My Tickets') }}
            </h2>
            <a href="{{ route('tickets.create') }}"
                class="inline-flex items-center px-4 py-2 bg-blue-600 hover:bg-blue-700 text-white font-medium rounded-lg transition-colors duration-200">
                <svg class="w-5 h-5 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" />
                </svg>
                Create New Ticket
            </a>
        </div>
    </x-slot>

    <div class="py-4">
        <div class="w-full px-3 sm:px-6">
            <!-- Filter Section -->
            <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg mb-6">
                <div class="p-6 border-b border-gray-200">
                    <div class="flex flex-wrap gap-4 items-end">
                        <div class="flex-1 min-w-64">
                            <label for="searchInput" class="block text-sm font-medium text-gray-700 mb-2">Search
                                Tickets</label>
                            <input type="text" name="search" id="searchInput" value="{{ request('search') }}"
                                class="w-full rounded-md border-gray-300 shadow-sm focus:border-blue-500 focus:ring-blue-500"
                                placeholder="Search by title, request number, or request details...">
                        </div>
                        <div class="flex-1 min-w-64">
                            <label for="statusFilter" class="block text-sm font-medium text-gray-700 mb-2">Filter by
                                Status</label>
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
                        </div>
                        <div>
                            @if (request('search') || request('status'))
                                <a href="{{ route('tickets.index') }}"
                                    class="px-4 py-2 bg-gray-500 hover:bg-gray-600 text-white font-medium rounded-md transition-colors duration-200">
                                    <i class="fas fa-times mr-2"></i>
                                    Clear
                                </a>
                            @endif
                        </div>
                    </div>
                </div>
            </div>

            <!-- Tickets Table -->
            <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg" id="ticketsContainer">
                @include('tickets.partials.tickets-table')
            </div>
        </div>
    </div>

    <script>
        document.addEventListener('DOMContentLoaded', function() {
            const searchInput = document.getElementById('searchInput');
            const statusFilter = document.getElementById('statusFilter');
            const ticketsContainer = document.getElementById('ticketsContainer');

            // Initialize currentPage from URL parameter
            const urlParams = new URLSearchParams(window.location.search);
            let currentPage = parseInt(urlParams.get('page') || 1);

            function fetchTickets() {
                const searchValue = searchInput.value;
                const statusValue = statusFilter.value;

                const params = new URLSearchParams({
                    page: currentPage,
                    ajax: '1'
                });

                if (searchValue) params.append('search', searchValue);
                if (statusValue) params.append('status', statusValue);

                fetch(`{{ route('tickets.index') }}?${params.toString()}`, {
                        headers: {
                            'X-Requested-With': 'XMLHttpRequest',
                            'Accept': 'application/json'
                        }
                    })
                    .then(response => response.json())
                    .then(data => {
                        ticketsContainer.innerHTML = data.html;
                    })
                    .catch(error => console.error('Error fetching tickets:', error));
            }

            // Event delegation: catch pagination link clicks inside the container
            ticketsContainer.addEventListener('click', function(e) {
                const link = e.target.closest('a[href]');
                if (!link) return;
                try {
                    const url = new URL(link.href);
                    if (!url.searchParams.has('page')) return;
                    e.preventDefault();
                    currentPage = parseInt(url.searchParams.get('page')) || 1;
                    fetchTickets();
                } catch (err) {}
            });

            // Debounced search - 1 second delay
            let searchTimeout;
            searchInput.addEventListener('input', function() {
                clearTimeout(searchTimeout);
                searchTimeout = setTimeout(function() {
                    currentPage = 1;
                    fetchTickets();
                }, 1000);
            });

            // Instant filter on status change
            statusFilter.addEventListener('change', function() {
                currentPage = 1;
                fetchTickets();
            });

            // Initial load
            fetchTickets();
        });

        // Cancel Modal Functions
        function openCancelModal(ticketId) {
            const modal = document.getElementById('cancelModal');
            const form = document.getElementById('cancelForm');
            const textarea = document.getElementById('cancellation_reason');

            // Store ticket ID in form data attribute for later use
            form.dataset.ticketId = ticketId;

            // Base URL aware of subdirectory deployments (e.g., /ticketing)
            const APP_BASE_URL = "{{ rtrim(url('/'), '/') }}";

            form.action = APP_BASE_URL + '/tickets/' + ticketId + '/cancel';

            // Clear previous input
            textarea.value = '';

            // Show modal (Bootstrap 4/5 compatible)
            modal.style.display = 'block';
            modal.classList.add('show');
            document.body.classList.add('modal-open');

            // Create backdrop
            const backdrop = document.createElement('div');
            backdrop.className = 'modal-backdrop fade show';
            backdrop.id = 'cancelModalBackdrop';
            document.body.appendChild(backdrop);

            // Focus on textarea
            setTimeout(() => textarea.focus(), 100);
        }

        function submitCancelForm(event) {
            event.preventDefault();
            const form = document.getElementById('cancelForm');
            const ticketId = form.dataset.ticketId;
            const reason = document.getElementById('cancellation_reason').value;

            if (!reason || reason.length < 10) {
                alert('Please provide a cancellation reason (minimum 10 characters).');
                return false;
            }

            // Get CSRF token
            const token = document.querySelector('meta[name="csrf-token"]')?.content ||
                document.querySelector('input[name="_token"]')?.value;

            if (!token) {
                console.error('CSRF token not found');
                alert('Security token not found. Please refresh the page and try again.');
                return false;
            }

            // Submit form
            form.submit();
            return false;
        }

        function closeCancelModal() {
            const modal = document.getElementById('cancelModal');
            const backdrop = document.getElementById('cancelModalBackdrop');

            modal.style.display = 'none';
            modal.classList.remove('show');
            document.body.classList.remove('modal-open');

            if (backdrop) {
                backdrop.remove();
            }
        }

        // Close modal on outside click
        document.getElementById('cancelModal')?.addEventListener('click', function(e) {
            if (e.target === this) {
                closeCancelModal();
            }
        });

        // Close modal on Escape key
        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') {
                closeCancelModal();
            }
        });
    </script>

    <!-- Cancel Reason Modal -->
    <div id="cancelModal" class="modal fade" tabindex="-1" role="dialog" style="display: none;">
        <div class="modal-dialog modal-dialog-centered" role="document">
            <div class="modal-content">
                <div class="modal-header bg-danger text-white">
                    <h5 class="modal-title">
                        <i class="fas fa-exclamation-triangle mr-2"></i>Request Ticket Cancellation
                    </h5>
                    <button type="button" class="close text-white" onclick="closeCancelModal()" aria-label="Close">
                        <span aria-hidden="true">&times;</span>
                    </button>
                </div>
                <form id="cancelForm" method="POST" action="" onsubmit="submitCancelForm(event)">
                    @csrf
                    <div class="modal-body">
                        <div class="alert alert-warning">
                            <i class="fas fa-info-circle mr-2"></i>
                            <strong>Note:</strong> Your cancellation request will be sent to the PIC for approval.
                        </div>
                        <div class="form-group">
                            <label for="cancellation_reason">
                                <i class="fas fa-comment-dots mr-1"></i>
                                Reason for Cancellation <span class="text-danger">*</span>
                            </label>
                            <textarea class="form-control" name="cancellation_reason" id="cancellation_reason" rows="4" required
                                minlength="10" maxlength="1000"
                                placeholder="Please explain why you want to cancel this ticket (minimum 10 characters)..."></textarea>
                            <small class="form-text text-muted">
                                Provide a clear reason so the PIC can understand your request.
                            </small>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" onclick="closeCancelModal()">
                            <i class="fas fa-times mr-1"></i>Close
                        </button>
                        <button type="submit" class="btn btn-danger">
                            <i class="fas fa-paper-plane mr-1"></i>Submit Cancellation Request
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</x-app-layout>
