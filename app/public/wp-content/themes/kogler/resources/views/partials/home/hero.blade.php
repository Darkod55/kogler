{{--
  Homepage hero. Sits under the site header. The capabilities row follows
  in the front-page template. Title and intro are ACF fields on the front
  page when that plugin is installed.

  Playlist videos are Media Library attachment IDs. Set them in $videoIds
  below (video 1, video 2, video 3). Optional posters are $posterIds in the
  same order. 0, a missing attachment, or a non-video is skipped.
--}}
@php
    $line1 = \App\helpers()->pageField('hero_title_line_1', 'Sleep Better');
    $line2 = \App\helpers()->pageField('hero_title_line_2', 'Drive Safer.');
    $intro = \App\helpers()->pageField('hero_intro', 'Premium truck mattresses and heavy-duty parts from America’s trusted manufacturer. Serving 500+ fleets nationwide with next-day shipping.');

    // TODO: set video 1 to its Media Library attachment ID.
    // While it stays 0, the homepage mp4 below plays so the hero is not blank.
    // Leave video 2 and video 3 at 0 until those files are in the library.
    $videoIds = [0, 0, 0];

    // Optional poster image ID for the video in the same slot. 0 means none.
    // Video 1 keeps the current cover while its poster ID is 0.
    $posterIds = [0, 0, 0];

    $attachmentUrl = static function (int $id, string $prefix): string {
        if ($id < 1 || ! function_exists('wp_get_attachment_url') || ! function_exists('get_post_mime_type')) {
            return '';
        }

        $mime = (string) get_post_mime_type($id);

        if ($mime === '' || ! str_starts_with($mime, $prefix)) {
            return '';
        }

        $url = wp_get_attachment_url($id);

        return is_string($url) ? $url : '';
    };

    $fallbackVideo = function_exists('content_url')
        ? content_url('uploads/2026/11/kogler-new-video-homepage.mp4')
        : '';
    $fallbackPoster = function_exists('content_url')
        ? content_url('uploads/2026/11/kogler-new-video-homepage-cover.webp')
        : '';

    $clips = [];

    foreach ($videoIds as $index => $id) {
        $id = (int) $id;
        $src = $attachmentUrl($id, 'video/');
        $usingFallback = false;

        if ($src === '' && $index === 0 && $id === 0) {
            $src = $fallbackVideo;
            $usingFallback = true;
        }

        if ($src === '') {
            continue;
        }

        $posterId = (int) ($posterIds[$index] ?? 0);
        $poster = $attachmentUrl($posterId, 'image/');

        if ($poster === '' && $usingFallback && $posterId === 0) {
            $poster = $fallbackPoster;
        }

        $clips[] = [
            'src' => $src,
            'poster' => $poster,
        ];
    }

    $clipCount = count($clips);
    $posterUrl = $clips[0]['poster'] ?? ($videoIds[0] === 0 ? $fallbackPoster : '');
    $shopUrl = function_exists('home_url') ? home_url('/shop/') : '/shop/';
@endphp
<section
  class="relative overflow-hidden bg-darker-blue text-white"
  style="height: calc(100vh - var(--site-header-h, 7rem)); height: calc(100svh - var(--site-header-h, 7rem));"
  x-data="heroPlaylist({{ (int) $clipCount }})"
>
  <div
    class="absolute inset-0 bg-darker-blue bg-cover bg-center"
    @if ($posterUrl !== '') style="background-image: url('{{ esc_url($posterUrl) }}')" @endif
  >
    @foreach ($clips as $index => $clip)
      <video
        x-ref="clip{{ $index }}"
        class="absolute inset-0 h-full w-full object-cover{{ $clipCount > 1 ? ' transition-opacity duration-1000 motion-reduce:transition-none' : '' }}"
        @if ($clipCount > 1)
          style="opacity: {{ $index === 0 ? '1' : '0' }}; z-index: {{ $index === 0 ? '10' : '0' }}"
          :style="{ opacity: active === {{ (int) $index }} ? 1 : 0, zIndex: active === {{ (int) $index }} ? 10 : 0 }"
        @endif
        src="{{ esc_url($clip['src']) }}"
        @if ($clip['poster'] !== '') poster="{{ esc_url($clip['poster']) }}" @endif
        @if ($index === 0) autoplay @endif
        muted
        playsinline
        @if ($clipCount === 1) loop @endif
        preload="{{ $clipCount === 1 ? 'metadata' : ($index <= 1 ? 'auto' : 'none') }}"
        @if ($clipCount > 1)
          x-on:timeupdate="onTime($event, {{ (int) $index }})"
          x-on:ended="onEnded({{ (int) $index }})"
        @endif
        aria-hidden="true"
        tabindex="-1"
      ></video>
    @endforeach
  </div>

  <div class="relative z-10 flex h-full flex-col justify-end px-clamp pb-16 min-[641px]:pb-[88px]">
    <div class="container">
      <div class="relative w-fit max-w-full">
        <div
          class="pointer-events-none absolute -z-10"
          aria-hidden="true"
          style="inset: -4.5rem -6rem -3rem -2.5rem; background: radial-gradient(ellipse 72% 78% at 22% 58%, color-mix(in srgb, var(--color-darker-blue) 88%, transparent) 0%, color-mix(in srgb, var(--color-darker-blue) 70%, transparent) 46%, transparent 74%)"
        ></div>

        <h1 class="mb-0 font-fraunces text-[56px] font-semibold leading-[0.92] tracking-[-2.5px] text-white min-[400px]:text-[clamp(4rem,8.4vw,8.25rem)]">
          {{ $line1 }}<br>
          <em class="font-medium italic text-secondary">{{ $line2 }}</em>
        </h1>

        <p class="mb-0 mt-6 max-w-[440px] font-jakarta text-[length:var(--font-size-tagline)] leading-[1.65] text-white/90">
          {{ $intro }}
        </p>
        <div class="mt-7 flex flex-wrap items-center gap-6">
          <a
            class="inline-flex items-center justify-center rounded-full bg-white px-[30px] py-[17px] text-[length:var(--font-size-base)] font-bold text-dark-blue no-underline transition-transform duration-150 hover:-translate-y-px motion-reduce:transform-none motion-reduce:transition-none focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-white"
            href="{{ $shopUrl }}"
          >Explore All Products</a>
          <button
            type="button"
            class="grid size-12 place-items-center rounded-full border-[1.5px] border-white/55 text-white hover:bg-white/10 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-white"
            @click="toggle()"
            :aria-label="playing ? 'Pause background video' : 'Play background video'"
            :aria-pressed="(! playing).toString()"
          >
            <svg x-show="playing" class="size-4" viewBox="0 0 16 16" fill="currentColor" aria-hidden="true">
              <rect x="3" y="2" width="3.5" height="12" rx="1" />
              <rect x="9.5" y="2" width="3.5" height="12" rx="1" />
            </svg>
            <svg x-show="! playing" x-cloak class="size-4" viewBox="0 0 16 16" fill="currentColor" aria-hidden="true">
              <path d="M4.5 2.8a1 1 0 0 1 1.5-.86l7 4.2a1 1 0 0 1 0 1.72l-7 4.2A1 1 0 0 1 4.5 13.2z" />
            </svg>
          </button>
        </div>
      </div>
    </div>
  </div>
</section>
