{{--
  Find a Distributor — hero
  No ACF. Heading and intro are edited in the variables below.
  Same section and left column as the Become a Distributor hero.
  No back link and no right-hand card: this page has no content for either.
--}}
@php
    $headingLead = 'Find a';
    $headingEmphasis = 'Distributor';
    $intro = 'Our products are sold through a network of trusted distribution partners. Search by location or brand to find the one nearest you. Don\'t see one close by? Contact us and we\'ll connect you.';
@endphp
<section class="bg-dark-blue p-clamp-xl text-white">
  <div class="container">
    <div class="flex flex-wrap items-start gap-14">
      <div class="min-w-[min(100%,460px)] shrink grow basis-[460px]">
        <h1 class="mb-0 font-fraunces">
          {{ $headingLead }} <em class="italic font-medium text-secondary">{{ $headingEmphasis }}</em>
        </h1>

        <p class="mt-8 mb-0 max-w-[560px] lead leading-[1.7] text-white/85">
          {{ $intro }}
        </p>
      </div>
    </div>
  </div>
</section>
