{{-- Must come before the app bundle. See App\Support\BrowserApiConfig. --}}
<script>
    window.__CRM_API_CONFIG__ = {{ \Illuminate\Support\Js::from((object) \App\Support\BrowserApiConfig::forPage()) }};
</script>
