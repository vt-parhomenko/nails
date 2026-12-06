{{-- 404: невідомий slug чи призупинений тенант, а для /b/{code} — недійсне посилання керування записом. --}}
@include('errors.layout', request()->is('b/*')
    ? ['title' => __('errors.manage_404_title'), 'text' => __('errors.manage_404_text')]
    : ['title' => __('errors.404_title'), 'text' => __('errors.404_text')])
