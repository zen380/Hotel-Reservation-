<div class="notif-center-wrapper" id="notifWrapper">
    <!-- Notification Bell Trigger -->
    <button class="notif-bell-btn" id="notifBtn" onclick="toggleNotifications()" aria-label="Notifications" title="Notifications">
        <svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"></path>
            <path d="M13.73 21a2 2 0 0 1-3.46 0"></path>
        </svg>
        <span class="notif-count-badge" id="notifBadge" style="display:none;">0</span>
    </button>

    <!-- MINIMALIST NOTIFICATION POPUP -->
    <div class="notif-center-dropdown" id="notifDropdown">
        <!-- Minimal Header -->
        <div class="notif-header">
            <div class="notif-header-left">
                <span class="notif-header-title">Notifications</span>
                <span class="notif-unread-pill" id="notifHeaderUnreadCount" style="display:none;">0</span>
            </div>
            <button type="button" class="notif-mark-all-btn" id="notifMarkAllBtn" onclick="markAllNotificationsAsRead()" title="Mark all as read">
                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>
                <span>Mark all read</span>
            </button>
        </div>

        <!-- Notification Rows List -->
        <div class="notif-body-list" id="notifBody">
            <div class="notif-loading-state">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="notif-spin-icon"><path d="M21 12a9 9 0 1 1-6.219-8.56"/></svg>
                <span>Loading notifications...</span>
            </div>
        </div>

        <!-- Minimal Footer -->
        <div class="notif-footer">
            <?php if(str_contains($_SERVER['SCRIPT_NAME'],'/admin/')): ?>
                <button type="button" class="notif-footer-link" onclick="document.getElementById('notifDropdown').classList.remove('show')">Close notifications</button>
            <?php else: ?>
                <a href="dashboard.php" class="notif-footer-link">View all in Guest Requests &rarr;</a>
            <?php endif; ?>
        </div>
    </div>
</div>

<style>
/* ── MINIMALIST & CLEAN NOTIFICATION SYSTEM ── */
.notif-center-wrapper {
    position: relative;
    display: inline-block;
}

/* Bell Trigger Button */
.notif-bell-btn {
    position: relative;
    display: flex;
    align-items: center;
    justify-content: center;
    width: 38px;
    height: 38px;
    border-radius: 50% !important;
    background: rgba(147, 51, 234, 0.08) !important;
    border: 1.5px solid rgba(168, 85, 247, 0.35) !important;
    color: #FFFFFF !important;
    cursor: pointer;
    transition: all 0.2s ease;
    outline: none;
}
.notif-bell-btn:hover {
    background: rgba(168, 85, 247, 0.18) !important;
    border-color: #a855f7 !important;
    transform: translateY(-1px);
    box-shadow: 0 4px 12px rgba(168, 85, 247, 0.25);
}
.notif-count-badge {
    position: absolute;
    top: -3px;
    right: -3px;
    min-width: 18px;
    height: 18px;
    padding: 0 4px;
    border-radius: 99px;
    background: #9333EA;
    color: #FFFFFF;
    font-size: 10px;
    font-weight: 800;
    display: flex;
    align-items: center;
    justify-content: center;
    border: 2px solid #1A102F;
    box-sizing: border-box;
    line-height: 1;
}

/* Clean Popover Dropdown */
.notif-center-dropdown {
    position: absolute;
    right: 0;
    top: calc(100% + 10px);
    width: 375px;
    background: #FFFFFF;
    border: 1px solid #E2E8F0;
    border-radius: 14px;
    box-shadow: 0 16px 36px -4px rgba(0, 0, 0, 0.12), 0 0 0 1px rgba(0, 0, 0, 0.04);
    z-index: 9999;
    display: none;
    flex-direction: column;
    overflow: hidden;
    opacity: 0;
    transform: translateY(-6px);
    transition: opacity 0.18s cubic-bezier(0.16, 1, 0.3, 1), transform 0.18s cubic-bezier(0.16, 1, 0.3, 1);
}
.notif-center-dropdown.show {
    display: flex;
    opacity: 1;
    transform: translateY(0);
}

@media (max-width: 480px) {
    .notif-center-dropdown {
        right: -10px;
        width: calc(100vw - 28px);
        max-width: 360px;
    }
}

/* Minimal Header */
.notif-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 14px 16px;
    border-bottom: 1px solid #F1F5F9;
    background: #FFFFFF;
}
.notif-header-left {
    display: flex;
    align-items: center;
    gap: 8px;
}
.notif-header-title {
    font-family: 'Outfit', 'Inter', sans-serif;
    font-size: 15px;
    font-weight: 700;
    color: #0F172A;
    letter-spacing: -0.2px;
}
.notif-unread-pill {
    padding: 2px 7px;
    border-radius: 99px;
    background: rgba(124, 58, 237, 0.1);
    color: #7C3AED;
    font-size: 11px;
    font-weight: 700;
    line-height: 1.2;
}
.notif-mark-all-btn {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    background: none;
    border: none;
    font-size: 12px;
    font-weight: 600;
    color: #64748B;
    cursor: pointer;
    padding: 4px 6px;
    border-radius: 6px;
    transition: all 0.15s ease;
}
.notif-mark-all-btn:hover {
    color: #7C3AED;
    background: rgba(124, 58, 237, 0.06);
}

/* List Container */
.notif-body-list {
    max-height: 380px;
    overflow-y: auto;
    background: #FFFFFF;
    overscroll-behavior: contain;
}
.notif-body-list::-webkit-scrollbar {
    width: 5px;
}
.notif-body-list::-webkit-scrollbar-thumb {
    background: #E2E8F0;
    border-radius: 4px;
}
.notif-body-list::-webkit-scrollbar-thumb:hover {
    background: #CBD5E1;
}

/* Single-Row Clean Notification Item */
.notif-row {
    display: flex;
    align-items: flex-start;
    gap: 12px;
    padding: 12px 16px;
    border-bottom: 1px solid #F1F5F9;
    cursor: pointer;
    text-decoration: none;
    color: inherit;
    position: relative;
    transition: background 0.12s ease;
}
.notif-row:last-child {
    border-bottom: none;
}
.notif-row:hover {
    background: #F8FAFC;
}
.notif-row.unread {
    background: rgba(124, 58, 237, 0.025);
}
.notif-row.unread:hover {
    background: rgba(124, 58, 237, 0.055);
}

/* Category Icon Avatar (32px) */
.notif-avatar {
    width: 32px;
    height: 32px;
    border-radius: 9px;
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
    margin-top: 1px;
}
.notif-avatar.cat-bookings { background: rgba(59, 130, 246, 0.1); color: #2563EB; }
.notif-avatar.cat-guest_request { background: rgba(124, 58, 237, 0.1); color: #7C3AED; }
.notif-avatar.cat-housekeeping { background: rgba(14, 165, 233, 0.1); color: #0284C7; }
.notif-avatar.cat-payments { background: rgba(16, 185, 129, 0.1); color: #059669; }
.notif-avatar.cat-maintenance { background: rgba(245, 158, 11, 0.12); color: #D97706; }
.notif-avatar.cat-refunds { background: rgba(239, 68, 68, 0.1); color: #DC2626; }
.notif-avatar.cat-checkins,
.notif-avatar.cat-checkouts,
.notif-avatar.cat-system { background: rgba(100, 116, 139, 0.1); color: #475569; }

/* Content Section */
.notif-content {
    flex: 1;
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: 2px;
}
.notif-row-top {
    display: flex;
    align-items: center;
    gap: 6px;
    line-height: 1.3;
}
.notif-row-title {
    font-size: 13px;
    font-weight: 600;
    color: #0F172A;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
.notif-row.unread .notif-row-title {
    font-weight: 700;
    color: #0F172A;
}
.notif-room-pill {
    padding: 1px 6px;
    border-radius: 4px;
    background: #F1F5F9;
    color: #475569;
    font-size: 10px;
    font-weight: 700;
    font-family: monospace;
    flex-shrink: 0;
}
.notif-row-msg {
    font-size: 12px;
    color: #64748B;
    line-height: 1.4;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
.notif-row-meta {
    font-size: 11px;
    color: #94A3B8;
    margin-top: 2px;
    display: flex;
    align-items: center;
    gap: 5px;
}

/* Right Status / Action */
.notif-row-right {
    display: flex;
    align-items: center;
    justify-content: center;
    margin-left: 6px;
    margin-top: 6px;
    flex-shrink: 0;
    width: 16px;
}
.notif-unread-dot {
    width: 7px;
    height: 7px;
    border-radius: 50%;
    background: #7C3AED;
    transition: opacity 0.15s ease;
}
.notif-dismiss-btn {
    display: none;
    align-items: center;
    justify-content: center;
    width: 18px;
    height: 18px;
    border-radius: 4px;
    background: none;
    border: none;
    color: #94A3B8;
    cursor: pointer;
    padding: 0;
}
.notif-row:hover .notif-dismiss-btn {
    display: flex;
}
.notif-row:hover .notif-unread-dot {
    display: none;
}
.notif-dismiss-btn:hover {
    color: #7C3AED;
    background: rgba(124, 58, 237, 0.08);
}

/* Minimal Footer */
.notif-footer {
    padding: 10px 16px;
    background: #F8FAFC;
    border-top: 1px solid #F1F5F9;
    text-align: center;
}
.notif-footer-link {
    font-size: 12px;
    font-weight: 600;
    color: #7C3AED;
    text-decoration: none;
    transition: color 0.15s ease;
}
.notif-footer-link:hover {
    color: #6D28D9;
    text-decoration: underline;
}

/* Empty State */
.notif-empty-state {
    padding: 42px 20px;
    text-align: center;
    color: #64748B;
}
.notif-empty-icon {
    width: 44px;
    height: 44px;
    border-radius: 50%;
    background: #F1F5F9;
    color: #94A3B8;
    display: flex;
    align-items: center;
    justify-content: center;
    margin: 0 auto 12px;
}
.notif-empty-title {
    font-size: 14px;
    font-weight: 700;
    color: #1E293B;
    margin-bottom: 2px;
}
.notif-empty-subtitle {
    font-size: 12px;
    color: #94A3B8;
}

/* Loading Spinner */
.notif-loading-state {
    padding: 36px 20px;
    text-align: center;
    color: #94A3B8;
    font-size: 12px;
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
}
.notif-spin-icon {
    animation: notifSpin 0.9s linear infinite;
}
@keyframes notifSpin {
    100% { transform: rotate(360deg); }
}
/* Bell Wobble Animation */
@keyframes notifBellWobble {
    0% { transform: rotate(0); }
    15% { transform: rotate(14deg); }
    30% { transform: rotate(-14deg); }
    45% { transform: rotate(10deg); }
    60% { transform: rotate(-10deg); }
    75% { transform: rotate(4deg); }
    100% { transform: rotate(0); }
}
.notif-bell-btn.wobble {
    animation: notifBellWobble 0.7s cubic-bezier(0.36, 0.07, 0.19, 0.97) both;
}

/* Floating Real-Time Toast Notifications */
.reserva-notif-toast-container {
    position: fixed;
    top: 24px;
    right: 24px;
    z-index: 999999;
    display: flex;
    flex-direction: column;
    gap: 10px;
    pointer-events: none;
}
.reserva-notif-toast {
    pointer-events: auto;
    width: 350px;
    max-width: calc(100vw - 32px);
    background: #FFFFFF;
    border-radius: 12px;
    box-shadow: 0 14px 34px rgba(0, 0, 0, 0.14), 0 0 0 1px rgba(0, 0, 0, 0.05);
    border-left: 4px solid #7C3AED;
    padding: 12px 14px;
    display: flex;
    align-items: flex-start;
    gap: 12px;
    opacity: 0;
    transform: translateX(40px);
    transition: all 0.28s cubic-bezier(0.16, 1, 0.3, 1);
    cursor: pointer;
}
.reserva-notif-toast.show {
    opacity: 1;
    transform: translateX(0);
}
.reserva-toast-avatar {
    width: 32px;
    height: 32px;
    border-radius: 8px;
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
    margin-top: 1px;
}
.reserva-toast-body {
    flex: 1;
    min-width: 0;
}
.reserva-toast-title {
    font-size: 13px;
    font-weight: 700;
    color: #0F172A;
    line-height: 1.25;
    margin-bottom: 2px;
}
.reserva-toast-msg {
    font-size: 12px;
    color: #475569;
    line-height: 1.35;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
.reserva-toast-meta {
    font-size: 11px;
    color: #94A3B8;
    margin-top: 4px;
    display: flex;
    align-items: center;
    gap: 6px;
}
.reserva-toast-close {
    background: none;
    border: none;
    color: #94A3B8;
    cursor: pointer;
    padding: 2px 6px;
    border-radius: 4px;
    line-height: 1;
    font-size: 16px;
}
.reserva-toast-close:hover {
    color: #475569;
    background: #F1F5F9;
}
</style>

<!-- API-driven controls removed from this copy. -->
