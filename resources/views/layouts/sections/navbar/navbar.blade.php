<!-- Navbar -->
@if (isset($navbarDetached) && $navbarDetached == 'navbar-detached')
<nav class="layout-navbar {{ $containerNav }} {{ $navbarDetached }} navbar navbar-expand-xl align-items-center bg-navbar-theme px-2 px-sm-3" id="layout-navbar">
    <div class="qams-navbar-content">@include('layouts/sections/navbar/navbar-partial')</div>
</nav>
@else
<nav class="layout-navbar navbar navbar-expand-xl align-items-center" id="layout-navbar">
    <div class="{{ $containerNav }}">@include('layouts/sections/navbar/navbar-partial')</div>
</nav>
@endif
<!-- / Navbar -->
