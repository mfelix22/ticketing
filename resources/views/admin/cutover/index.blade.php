<x-app-layout>
    <div class="w-full min-h-screen bg-gray-100 p-6 md:p-8 cutover-page">
        <div class="max-w-5xl mx-auto space-y-6">
            <!-- Header Banner -->
            <div class="bg-white rounded-xl shadow-md overflow-hidden">
                <div class="px-6 py-6" style="background: linear-gradient(90deg, #1d4ed8 0%, #1e3a8a 100%);">
                    <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-4">
                        <div class="flex items-center gap-4">
                            <div class="w-12 h-12 rounded-xl flex items-center justify-center flex-shrink-0"
                                 style="background-color: rgba(255,255,255,0.18);">
                                <i class="fas fa-exchange-alt text-xl" style="color: #ffffff;"></i>
                            </div>
                            <div>
                                <h2 class="text-2xl font-bold" style="color: #ffffff; margin: 0;">Migration &amp; Cutover Control</h2>
                                <p class="text-sm mt-1" style="color: #dbeafe; margin-bottom: 0;">
                                    Kontrol cutover aman untuk SDP Ticketing &mdash; kunci akses non-Super-Admin, hentikan background job sebelum backup, dan alihkan user ke HARENT Portal.
                                </p>
                            </div>
                        </div>
                        <a href="{{ route('admin.backups.index') }}"
                           class="inline-flex items-center gap-2 px-4 py-2 rounded-lg text-xs font-semibold transition-all"
                           style="background-color: rgba(255,255,255,0.16); color: #ffffff; border: 1px solid rgba(255,255,255,0.35); text-decoration: none;">
                            <i class="fas fa-database"></i>
                            Buka Database &amp; Attachments Backup
                        </a>
                    </div>
                </div>
            </div>

            <!-- Flash Messages -->
            @if (session('success'))
                <div class="flex items-center p-4 rounded-xl border"
                     style="background-color: #f0fdf4; border-color: #bbf7d0; color: #166534;">
                    <i class="fas fa-check-circle text-lg flex-shrink-0 mr-3" style="color: #16a34a;"></i>
                    <span class="text-sm font-medium">{{ session('success') }}</span>
                </div>
            @endif

            @if (session('error'))
                <div class="flex items-center p-4 rounded-xl border"
                     style="background-color: #fef2f2; border-color: #fecaca; color: #991b1b;">
                    <i class="fas fa-exclamation-circle text-lg flex-shrink-0 mr-3" style="color: #dc2626;"></i>
                    <span class="text-sm font-medium">{{ session('error') }}</span>
                </div>
            @endif

            @if ($errors->any())
                <div class="p-4 rounded-xl border"
                     style="background-color: #fef2f2; border-color: #fecaca; color: #991b1b;">
                    <ul class="list-disc list-inside text-sm space-y-1 m-0">
                        @foreach ($errors->all() as $err)
                            <li>{{ $err }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <!-- Live Backup Readiness Status Banner (Auto-Polls Every 5s) -->
            <div id="cutover-status-banner"
                 class="rounded-xl border p-5 shadow-sm transition-all"
                 style="{{ $jobInfo['running']
                     ? 'background-color: #fef2f2; border-color: #fca5a5;'
                     : ($jobInfo['safe_to_backup']
                         ? 'background-color: #f0fdf4; border-color: #86efac;'
                         : 'background-color: #fffbeb; border-color: #fcd34d;') }}">
                <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-3">
                    <div class="flex items-start gap-3">
                        <div id="cutover-status-dot"
                             class="mt-1 w-3.5 h-3.5 rounded-full flex-shrink-0 {{ $jobInfo['running'] ? 'animate-pulse' : '' }}"
                             style="background-color: {{ $jobInfo['running'] ? '#dc2626' : ($jobInfo['safe_to_backup'] ? '#16a34a' : '#d97706') }};"></div>
                        <div>
                            <h3 id="cutover-status-title" class="text-base font-bold m-0"
                                style="color: {{ $jobInfo['running'] ? '#991b1b' : ($jobInfo['safe_to_backup'] ? '#166534' : '#92400e') }};">
                                @if ($jobInfo['running'])
                                    JOB SEDANG BERJALAN &mdash; JANGAN BACKUP DULU
                                @elseif ($jobInfo['safe_to_backup'])
                                    AMAN UNTUK BACKUP &mdash; 0 JOB AKTIF &amp; FREEZE AKTIF
                                @else
                                    BELUM DIBEKUKAN &mdash; NYALAKAN TOGGLE 1 &amp; 2 SEBELUM BACKUP
                                @endif
                            </h3>
                            <p id="cutover-status-detail" class="text-xs mt-1 mb-0"
                               style="color: {{ $jobInfo['running'] ? '#b91c1c' : ($jobInfo['safe_to_backup'] ? '#15803d' : '#a16207') }};">
                                @if ($jobInfo['running'])
                                    Aktif: {{ $jobInfo['owner'] }} (sisa estimasi {{ $jobInfo['remaining_seconds'] }} dtk). Tunggu selesai sebelum mengambil backup DB &amp; attachments.
                                @elseif ($jobInfo['safe_to_backup'])
                                    Scheduled job (tickets:check-overdue) dibekukan dan tidak ada worker aktif.
                                    {{ $maintenanceMode ? 'Maintenance Mode juga AKTIF (tidak ada tiket baru masuk) — siap backup di menu Database Backup.' : 'Disarankan nyalakan Toggle 1 (Maintenance Mode) juga agar user tidak membuat tiket baru saat backup.' }}
                                @else
                                    Untuk backup migrasi yang 100% konsisten, aktifkan Toggle 1 (Maintenance Mode) + Toggle 2 (Freeze Background Jobs), lalu jalankan Database &amp; Attachments Backup.
                                @endif
                            </p>
                        </div>
                    </div>
                    <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-xs font-semibold flex-shrink-0"
                          style="background-color: rgba(255,255,255,0.75); color: #475569; border: 1px solid #cbd5e1;">
                        <i class="fas fa-sync-alt fa-spin" style="font-size: 10px;"></i>
                        Live Check (5s)
                    </span>
                </div>
            </div>

            <!-- 3 Cutover Toggles -->
            <div class="space-y-4">
                <!-- TOGGLE 1: Maintenance Mode -->
                <div class="bg-white rounded-xl shadow-sm border p-6"
                     style="border-color: {{ $maintenanceMode ? '#f59e0b' : '#e5e7eb' }};">
                    <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-4">
                        <div class="space-y-1.5 flex-1">
                            <div class="flex items-center gap-2.5 flex-wrap">
                                <span class="px-2.5 py-0.5 rounded-md text-xs font-bold uppercase tracking-wider"
                                      style="background-color: #f1f5f9; color: #334155;">TOGGLE 1</span>
                                <h3 class="text-lg font-bold m-0" style="color: #0f172a;">Maintenance Mode (Super Admin Only)</h3>
                                <span class="px-2.5 py-0.5 rounded-full text-xs font-bold"
                                      style="{{ $maintenanceMode ? 'background-color: #fef3c7; color: #b45309; border: 1px solid #fcd34d;' : 'background-color: #f1f5f9; color: #64748b;' }}">
                                    {{ $maintenanceMode ? 'ON' : 'OFF' }}
                                </span>
                            </div>
                            <p class="text-sm m-0" style="color: #475569;">
                                Saat <strong>ON</strong>: seluruh user non-Super-Admin otomatis di-logout, sesi DB mereka dihapus, dan seluruh halaman publik (<code>/</code>, <code>/login</code>, <code>/register</code>) menampilkan layar penuh <strong>App Under Maintenance (HTTP 503)</strong> tanpa form login.
                            </p>
                            <div class="flex items-center gap-2 pt-1 flex-wrap text-xs" style="color: #64748b;">
                                <span>Super Admin Bypass Login:</span>
                                <code id="bypass-url-1" class="px-2 py-1 rounded font-mono font-semibold"
                                      style="background-color: #ecfdf5; color: #047857; border: 1px solid #a7f3d0;">{{ $adminBypassUrl }}</code>
                                <button type="button" onclick="copyBypassUrl()"
                                        class="px-2.5 py-1 rounded text-xs font-semibold border transition-colors"
                                        style="background-color: #f8fafc; color: #334155; border-color: #cbd5e1;">
                                    <i class="fas fa-copy mr-1"></i>Copy
                                </button>
                            </div>
                        </div>

                        <form method="POST" action="{{ route('admin.cutover.toggle') }}" class="flex-shrink-0"
                              onsubmit="return confirm('{{ $maintenanceMode ? 'Matikan Maintenance Mode? Semua user akan bisa login kembali.' : 'Aktifkan Maintenance Mode? Semua user non-Super-Admin akan langsung di-logout!' }}');">
                            @csrf
                            <input type="hidden" name="feature" value="maintenance_mode">
                            <input type="hidden" name="enabled" value="{{ $maintenanceMode ? '0' : '1' }}">
                            <button type="submit"
                                    class="px-5 py-2.5 rounded-lg text-sm font-bold shadow-sm transition-all"
                                    style="{{ $maintenanceMode
                                        ? 'background-color: #475569; color: #ffffff; border: none;'
                                        : 'background-color: #d97706; color: #ffffff; border: none;' }}">
                                <i class="fas {{ $maintenanceMode ? 'fa-unlock' : 'fa-tools' }} mr-2"></i>
                                {{ $maintenanceMode ? 'Matikan Maintenance' : 'Aktifkan Maintenance' }}
                            </button>
                        </form>
                    </div>
                </div>

                <!-- TOGGLE 2: Freeze Background Jobs -->
                <div class="bg-white rounded-xl shadow-sm border p-6"
                     style="border-color: {{ $syncFrozen ? '#dc2626' : '#e5e7eb' }};">
                    <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-4">
                        <div class="space-y-1.5 flex-1">
                            <div class="flex items-center gap-2.5 flex-wrap">
                                <span class="px-2.5 py-0.5 rounded-md text-xs font-bold uppercase tracking-wider"
                                      style="background-color: #f1f5f9; color: #334155;">TOGGLE 2</span>
                                <h3 class="text-lg font-bold m-0" style="color: #0f172a;">Freeze Background Jobs (Safe Backup Mode)</h3>
                                <span class="px-2.5 py-0.5 rounded-full text-xs font-bold"
                                      style="{{ $syncFrozen ? 'background-color: #fee2e2; color: #b91c1c; border: 1px solid #fca5a5;' : 'background-color: #f1f5f9; color: #64748b;' }}">
                                    {{ $syncFrozen ? 'ON' : 'OFF' }}
                                </span>
                            </div>
                            <p class="text-sm m-0" style="color: #475569;">
                                Saat <strong>ON</strong>: membekukan seluruh scheduled background job (<code>tickets:check-overdue</code>) agar database tidak berubah saat Anda menjalankan backup SQL &amp; Attachments untuk migrasi ke HARENT Portal. Menu <strong>Database Backup</strong> tetap dapat diakses oleh Super Admin.
                            </p>
                        </div>

                        <form method="POST" action="{{ route('admin.cutover.toggle') }}" class="flex-shrink-0"
                              onsubmit="return confirm('{{ $syncFrozen ? 'Matikan Background Job Freeze? Scheduled overdue check akan berjalan kembali.' : 'Aktifkan Background Job Freeze untuk persiapan backup?' }}');">
                            @csrf
                            <input type="hidden" name="feature" value="sync_frozen">
                            <input type="hidden" name="enabled" value="{{ $syncFrozen ? '0' : '1' }}">
                            <button type="submit"
                                    class="px-5 py-2.5 rounded-lg text-sm font-bold shadow-sm transition-all"
                                    style="{{ $syncFrozen
                                        ? 'background-color: #475569; color: #ffffff; border: none;'
                                        : 'background-color: #dc2626; color: #ffffff; border: none;' }}">
                                <i class="fas {{ $syncFrozen ? 'fa-play' : 'fa-snowflake' }} mr-2"></i>
                                {{ $syncFrozen ? 'Matikan Freeze' : 'Bekukan Background Job' }}
                            </button>
                        </form>
                    </div>
                </div>

                <!-- TOGGLE 3: Auto-Redirect to HARENT Portal -->
                <div class="bg-white rounded-xl shadow-sm border p-6"
                     style="border-color: {{ $redirectEnabled ? '#2563eb' : '#e5e7eb' }};">
                    <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-4">
                        <div class="space-y-1.5 flex-1">
                            <div class="flex items-center gap-2.5 flex-wrap">
                                <span class="px-2.5 py-0.5 rounded-md text-xs font-bold uppercase tracking-wider"
                                      style="background-color: #f1f5f9; color: #334155;">TOGGLE 3</span>
                                <h3 class="text-lg font-bold m-0" style="color: #0f172a;">Auto-Redirect ke HARENT Portal</h3>
                                <span class="px-2.5 py-0.5 rounded-full text-xs font-bold"
                                      style="{{ $redirectEnabled ? 'background-color: #dbeafe; color: #1d4ed8; border: 1px solid #93c5fd;' : 'background-color: #f1f5f9; color: #64748b;' }}">
                                    {{ $redirectEnabled ? 'ON' : 'OFF' }}
                                </span>
                            </div>
                            <p class="text-sm m-0" style="color: #475569;">
                                Saat <strong>ON</strong>: setiap user non-Super-Admin yang membuka aplikasi lama (termasuk <code>/</code> dan <code>/login</code>) otomatis di-logout dan langsung dialihkan (<code>HTTP 302</code>) ke URL HARENT Portal baru.
                            </p>
                            <div class="flex items-center gap-3 pt-1 flex-wrap text-xs" style="color: #64748b;">
                                <span>Target URL:
                                    <code class="px-2 py-1 rounded font-mono font-semibold"
                                          style="background-color: #eff6ff; color: #1d4ed8; border: 1px solid #bfdbfe;">
                                        {{ $redirectUrl !== '' ? $redirectUrl : '(Belum diisi — isi di bawah terlebih dahulu)' }}
                                    </code>
                                </span>
                                <span>Bypass Login:
                                    <code class="px-2 py-1 rounded font-mono font-semibold"
                                          style="background-color: #ecfdf5; color: #047857; border: 1px solid #a7f3d0;">{{ $adminBypassUrl }}</code>
                                </span>
                            </div>
                        </div>

                        <form method="POST" action="{{ route('admin.cutover.toggle') }}" class="flex-shrink-0"
                              onsubmit="return confirm('{{ $redirectEnabled ? 'Matikan Auto-Redirect?' : 'Aktifkan Auto-Redirect? Semua user non-Super-Admin akan langsung diarahkan ke HARENT Portal!' }}');">
                            @csrf
                            <input type="hidden" name="feature" value="redirect_enabled">
                            <input type="hidden" name="enabled" value="{{ $redirectEnabled ? '0' : '1' }}">
                            <button type="submit"
                                    class="px-5 py-2.5 rounded-lg text-sm font-bold shadow-sm transition-all"
                                    style="{{ $redirectEnabled
                                        ? 'background-color: #475569; color: #ffffff; border: none;'
                                        : 'background-color: #2563eb; color: #ffffff; border: none;' }}">
                                <i class="fas {{ $redirectEnabled ? 'fa-stop-circle' : 'fa-external-link-alt' }} mr-2"></i>
                                {{ $redirectEnabled ? 'Matikan Redirect' : 'Aktifkan Redirect' }}
                            </button>
                        </form>
                    </div>
                </div>
            </div>

            <!-- Settings Card: Maintenance Message & Redirect Target URL -->
            <div class="bg-white rounded-xl shadow-sm border border-gray-200 overflow-hidden">
                <div class="px-6 py-4 border-b border-gray-200 bg-gray-50">
                    <h3 class="text-base font-bold m-0" style="color: #0f172a;">
                        <i class="fas fa-sliders-h mr-2 text-blue-600"></i>Pengaturan Pesan Maintenance &amp; URL HARENT Portal
                    </h3>
                </div>
                <form method="POST" action="{{ route('admin.cutover.settings') }}" class="p-6 space-y-4">
                    @csrf
                    <div>
                        <label for="redirect_url" class="block text-sm font-semibold mb-1.5" style="color: #334155;">
                            Target URL HARENT Portal (untuk Toggle 3 Auto-Redirect)
                        </label>
                        <input type="url" id="redirect_url" name="redirect_url"
                               value="{{ old('redirect_url', $redirectUrl) }}"
                               placeholder="https://harent-portal.hartonomotor-group.com"
                               class="form-control w-full rounded-lg text-sm">
                        <p class="text-xs mt-1 mb-0" style="color: #64748b;">
                            Wajib diawali <code>https://</code> atau <code>http://</code>. Disimpan di <code>storage/app/cutover_control.json</code> (persisten di Docker volume).
                        </p>
                    </div>

                    <div>
                        <label for="maintenance_message" class="block text-sm font-semibold mb-1.5" style="color: #334155;">
                            Pesan Layar App Under Maintenance (untuk Toggle 1)
                        </label>
                        <textarea id="maintenance_message" name="maintenance_message" rows="3"
                                  class="form-control w-full rounded-lg text-sm">{{ old('maintenance_message', $maintenanceMessage) }}</textarea>
                    </div>

                    <div class="flex justify-end">
                        <button type="submit"
                                class="px-5 py-2.5 rounded-lg text-sm font-bold text-white shadow-sm"
                                style="background-color: #1d4ed8; border: none;">
                            <i class="fas fa-save mr-2"></i>Simpan Pengaturan
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    @push('scripts')
    <script>
        function copyBypassUrl() {
            const text = document.getElementById('bypass-url-1')?.innerText?.trim();
            if (!text) return;
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(text).then(() => alert('Admin Bypass URL disalin: ' + text));
            } else {
                prompt('Salin Admin Bypass URL:', text);
            }
        }

        (function pollCutoverStatus() {
            const statusUrl = @json(route('admin.cutover.status'));
            const banner = document.getElementById('cutover-status-banner');
            const dot = document.getElementById('cutover-status-dot');
            const title = document.getElementById('cutover-status-title');
            const detail = document.getElementById('cutover-status-detail');

            async function refresh() {
                try {
                    const res = await fetch(statusUrl, { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
                    if (!res.ok) return;
                    const data = await res.json();
                    const job = data.job || {};

                    if (job.running) {
                        banner.style.backgroundColor = '#fef2f2';
                        banner.style.borderColor = '#fca5a5';
                        dot.style.backgroundColor = '#dc2626';
                        dot.classList.add('animate-pulse');
                        title.style.color = '#991b1b';
                        title.textContent = 'JOB SEDANG BERJALAN — JANGAN BACKUP DULU';
                        detail.style.color = '#b91c1c';
                        detail.textContent = `Aktif: ${job.owner || 'job'} (sisa estimasi ${job.remaining_seconds || 0} dtk). Tunggu selesai sebelum mengambil backup DB & attachments.`;
                    } else if (job.safe_to_backup) {
                        banner.style.backgroundColor = '#f0fdf4';
                        banner.style.borderColor = '#86efac';
                        dot.style.backgroundColor = '#16a34a';
                        dot.classList.remove('animate-pulse');
                        title.style.color = '#166534';
                        title.textContent = 'AMAN UNTUK BACKUP — 0 JOB AKTIF & FREEZE AKTIF';
                        detail.style.color = '#15803d';
                        detail.textContent = data.maintenance_mode
                            ? 'Scheduled job (tickets:check-overdue) dibekukan, 0 worker aktif, dan Maintenance Mode AKTIF — siap backup di menu Database Backup.'
                            : 'Scheduled job (tickets:check-overdue) dibekukan dan tidak ada worker aktif. Disarankan nyalakan Toggle 1 (Maintenance Mode) juga agar user tidak membuat tiket baru saat backup.';
                    } else {
                        banner.style.backgroundColor = '#fffbeb';
                        banner.style.borderColor = '#fcd34d';
                        dot.style.backgroundColor = '#d97706';
                        dot.classList.remove('animate-pulse');
                        title.style.color = '#92400e';
                        title.textContent = 'BELUM DIBEKUKAN — NYALAKAN TOGGLE 1 & 2 SEBELUM BACKUP';
                        detail.style.color = '#a16207';
                        detail.textContent = 'Untuk backup migrasi yang 100% konsisten, aktifkan Toggle 1 (Maintenance Mode) + Toggle 2 (Freeze Background Jobs), lalu jalankan Database & Attachments Backup.';
                    }
                } catch (e) {
                    // Ignore transient network errors
                }
            }

            setInterval(refresh, 5000);
        })();
    </script>
    @endpush
</x-app-layout>
