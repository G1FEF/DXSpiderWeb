# Report node software and versions to configured read-only collectors.
# Install this command on the DXSpider node and set @main::webnodes_collectors.

my ($self) = @_;
my %collectors = map { uc($_) => 1 } @main::webnodes_collectors;
return (1, $self->msg('e5')) unless $collectors{uc($self->call)};

my @out = ('DXSPIDER-NODE-SOFTWARE 1');
for my $node (sort { $a->call cmp $b->call } Route::Node::get_all()) {
    my $call = $node->call;
    next unless $call =~ /\A[A-Z0-9]{2,10}(?:-[0-9]{1,2})?\z/;

    my $user = DXUser::get_current($call);
    my $software = '';
    my $version = $node->version || ($user && $user->version) || '';
    my $build = $node->build || ($user && $user->build) || '';

    if ($call eq $main::mycall) {
        ($software, $version, $build) = ('DXSP', $main::version, $main::build);
    } elsif ($user && $user->is_ccluster) {
        $software = 'CCCL';
    } elsif ($user && $user->is_arcluster) {
        $software = 'AR-C';
    } elsif ($user && $user->is_clx) {
        $software = 'CLX';
    } elsif ($user && $user->is_dxnet) {
        $software = 'DXNT';
    } elsif ($user && $user->is_ak1a) {
        $software = 'AK1A';
    } elsif ($user && $user->is_spider) {
        $software = 'DXSP';
        if ($version =~ /\A[0-9]+(?:\.[0-9]+)?\z/) {
            $version /= 100 if $version > 5400;
            $version -= 53 if $version > 54;
        }
    }

    next unless $software;
    if ($software ne 'DXSP' && $version =~ /\A[0-9]{3,}\z/) {
        my ($major, $minor, $patch) = unpack('AAA*', $version);
        $version = "$major-$minor.$patch";
    }
    $version = '-' unless $version =~ /\A[0-9]+(?:-[0-9]+)?(?:\.[0-9]+)+\z/;
    $build = '-' unless $software eq 'DXSP' && $build =~ /\A[1-9][0-9]*\z/;
    push @out, join(' ', $call, $software, $version, $build);
}
push @out, 'END DXSPIDER-NODE-SOFTWARE';
return (1, @out);
