@extends('layouts.librenmsv1')

@section('title', 'LibreNMS-MTR Settings')

@section('content')
<div class="container-fluid" style="margin-top: 10px;">
    @include('mtr::hooks.settings-panel')
</div>
@endsection
