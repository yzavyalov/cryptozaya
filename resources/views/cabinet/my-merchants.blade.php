@extends('cabinet.layout.template')

@section('page-title', 'My merchants')

@section('content')
    @include('cabinet.merchants.list', ['merchants'=>$merchants])
    <div class="mt-3">{{ $merchants->links() }}</div>
@endsection
