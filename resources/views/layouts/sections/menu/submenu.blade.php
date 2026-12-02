@php
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
@endphp

<ul class="menu-sub">
  @if (isset($menu))
    @foreach ($menu as $submenu)

    {{-- active menu method --}}
    @php
      $activeClass = null;
      $active = 'active open';
      $currentRouteName = Route::currentRouteName();

      if ($currentRouteName === $submenu->slug) {
          $activeClass = 'active';
      }
      elseif ($currentRouteName === 'qams.system' && isset($submenu->systemKey) && (
          $submenu->systemKey === request()->route('system') ||
          Str::slug(config("qams.systems.{$submenu->systemKey}.name", '')) === request()->route('system')
      )) {
          $activeClass = 'active';
      }
      elseif (isset($submenu->submenu)) {
        if (gettype($submenu->slug) === 'array') {
          foreach($submenu->slug as $slug){
            if (str_contains($currentRouteName,$slug) and strpos($currentRouteName,$slug) === 0) {
                $activeClass = $active;
            }
          }
        }
        else{
          if (str_contains($currentRouteName,$submenu->slug) and strpos($currentRouteName,$submenu->slug) === 0) {
            $activeClass = $active;
          }
        }
      }
    @endphp

      <li class="menu-item {{$activeClass}}">
        <a href="{{ isset($submenu->systemKey) ? route('qams.system', ['system' => Str::slug(config("qams.systems.{$submenu->systemKey}.name", $submenu->systemKey))]) : (isset($submenu->url) ? url($submenu->url) : 'javascript:void(0)') }}" class="{{ isset($submenu->submenu) ? 'menu-link menu-toggle' : 'menu-link' }}" @if (isset($submenu->target) and !empty($submenu->target)) target="_blank" @endif>
          @if (isset($submenu->icon))
          <i class="{{ $submenu->icon }}"></i>
          @else
          <i class="qams-submenu-icon menu-icon icon-base ri {{ $submenu->railIcon ?? 'ri-file-list-3-line' }}" aria-hidden="true"></i>
          @endif
          <div>{{ isset($submenu->name) ? __($submenu->name) : '' }}</div>
          @if (($submenu->slug ?? null) === 'quality-forms.requests' && $canManageQualityForms && ($pendingDownloadRequestCount ?? 0) > 0)
            <span class="badge rounded-pill bg-danger ms-auto qams-sidebar-request-count" aria-label="{{ $pendingDownloadRequestCount }} pending download requests">{{ $pendingDownloadRequestCount > 99 ? '99+' : $pendingDownloadRequestCount }}</span>
          @elseif (isset($submenu->badge))
            <div class="badge bg-{{ $submenu->badge[0] }} rounded-pill ms-auto">{{ $submenu->badge[1] }}</div>
          @endif
        </a>

        {{-- submenu --}}
        @if (isset($submenu->submenu))
          @include('layouts.sections.menu.submenu',['menu' => $submenu->submenu])
        @endif
      </li>
    @endforeach
  @endif
</ul>
