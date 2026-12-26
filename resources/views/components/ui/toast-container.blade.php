@props([
    'context' => 'default',
])

<section
    x-data="adasiToastCenter"
    x-ref="region"
    popover="manual"
    class="adasi-toast-region {{ $context === 'app' ? 'adasi-toast-region--app' : '' }}"
    aria-label="{{ __('common.notification.title') }}"
    aria-relevant="additions text"
    @focusin="captureReturnFocus($event)"
>
    <p class="tw:sr-only">{{ __('common.notification.title') }}</p>
    <div id="adasi-toast-announcer" x-ref="announcerPolite" class="tw:sr-only" aria-live="polite" aria-atomic="true"></div>
    <div id="adasi-toast-announcer-assertive" x-ref="announcerAssertive" class="tw:sr-only" aria-live="assertive" aria-atomic="true"></div>
    <template x-for="toast in state.visible" :key="toast.id">
        <article
            x-show="toast.visible"
            x-transition:enter="adasi-toast-enter"
            x-transition:enter-start="adasi-toast-enter-start"
            x-transition:enter-end="adasi-toast-enter-end"
            x-transition:leave="adasi-toast-leave"
            x-transition:leave-start="adasi-toast-leave-start"
            x-transition:leave-end="adasi-toast-leave-end"
            class="adasi-toast"
            :class="toastClass(toast)"
            :data-toast-id="toast.id"
            :role="toastRole(toast)"
            :aria-live="toastAriaLive(toast)"
            aria-atomic="true"
            @mouseenter="pause(toast.id)"
            @mouseleave="resume(toast.id)"
            @focusin="pause(toast.id)"
            @focusout="resume(toast.id)"
        >
            <div class="adasi-toast__header">
                <span class="adasi-toast__icon" aria-hidden="true">
                    <x-ui.icon name="circle-check" x-show="toastIconIs(toast, 'circle-check')" />
                    <x-ui.icon name="circle-x" x-show="toastIconIs(toast, 'circle-x')" />
                    <x-ui.icon name="triangle-alert" x-show="toastIconIs(toast, 'triangle-alert')" />
                    <x-ui.icon name="info" x-show="toastIconIs(toast, 'info')" />
                    <x-ui.icon name="message-square-text" x-show="toastIconIs(toast, 'message-square-text')" />
                    <span
                        x-show="toastIconIs(toast, 'loader-circle')"
                        class="adasi-toast__progress-ring"
                        :class="progressRingClass(toast)"
                    >
                        <svg viewBox="0 0 20 20" focusable="false">
                            <circle class="adasi-toast__progress-ring-track" cx="10" cy="10" r="8"></circle>
                            <circle
                                class="adasi-toast__progress-ring-value"
                                cx="10"
                                cy="10"
                                r="8"
                                :style="progressRingStyle(toast)"
                            ></circle>
                        </svg>
                    </span>
                </span>

                <div class="adasi-toast__heading">
                    <p class="adasi-toast__title" x-text="toast.title"></p>
                    <time x-show="toast.timestamp" class="adasi-toast__timestamp" x-text="toast.timestamp"></time>
                </div>

                <button
                    type="button"
                    class="adasi-toast__close ui-focus-ring tw:border-0 tw:bg-transparent"
                    @click="dismiss(toast.id)"
                    aria-label="{{ __('common.notification.dismiss') }}"
                >
                    <x-ui.icon name="x" size="sm" />
                </button>
            </div>

            <p x-show="toast.message" class="adasi-toast__message" x-text="toast.message"></p>

            <div x-show="toast.hasProgress" class="adasi-toast__progress-block">
                <div class="adasi-toast__progress-meta">
                    <span x-text="toast.progressLabel"></span>
                    <span
                        x-show="isDeterminate(toast)"
                        class="adasi-toast__progress-value ui-tabular-nums"
                        x-text="progressPercentText(toast)"
                    ></span>
                </div>

                <div
                    class="adasi-toast__progress"
                    :class="progressBarWrapClass(toast)"
                    role="progressbar"
                    aria-valuemin="0"
                    aria-valuemax="100"
                    :aria-valuenow="progressValueNow(toast)"
                    :aria-label="progressAriaLabel(toast)"
                >
                    <span
                        class="adasi-toast__progress-bar"
                        :style="progressBarStyle(toast)"
                    ></span>
                </div>
            </div>

            <div x-show="hasActions(toast)" class="adasi-toast__actions">
                <span class="tw:sr-only">{{ __('js.toast.actions_available') }}</span>
                <template x-for="(action, index) in toast.actions" :key="actionKey(toast, index)">
                    <button
                        type="button"
                        class="adasi-toast__action ui-focus-ring"
                        :class="actionClass(action)"
                        :disabled="action.disabled"
                        @click="runAction(toast.id, action)"
                        x-text="action.label"
                    ></button>
                </template>
            </div>
        </article>
    </template>
</section>
