package TRUview::ScriptDecoder;

use strict;
use warnings;
use Exporter 'import';

use Digest::SHA qw(sha256);
use Math::BigInt;

our @EXPORT_OK = qw(
    decode_script
    encode_p2pkh_address
    decode_p2pkh_address
);

use constant MAINNET_P2PKH_VERSION => 0x41;

my $BASE58_ALPHABET =
    '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';

sub _hex_valid {
    my ($hex) = @_;
    return defined($hex) && $hex =~ /\A(?:[0-9a-fA-F]{2})*\z/;
}

sub _ascii {
    my ($hex) = @_;
    my $bytes = pack('H*', $hex);
    $bytes =~ s/[^\x20-\x7e]/./g;
    return $bytes;
}

sub _checksum {
    my ($data) = @_;
    return substr(sha256(sha256($data)), 0, 4);
}

# Convert binary bytes to Base58.
sub _base58_encode {
    my ($bytes) = @_;

    my $zeroes = 0;
    $zeroes++ while $zeroes < length($bytes)
        && substr($bytes, $zeroes, 1) eq "\x00";

    my $hex = unpack('H*', $bytes);
    my $number = Math::BigInt->from_hex("0x$hex");

    my $encoded = '';

    while (!$number->is_zero()) {
        my $remainder = $number->copy()->bmod(58)->numify();
        $number->bdiv(58);
        $encoded = substr($BASE58_ALPHABET, $remainder, 1) . $encoded;
    }

    return ('1' x $zeroes) . $encoded;
}

# Convert Base58 to binary bytes.
sub _base58_decode {
    my ($address) = @_;

    die "Empty Base58 address\n"
        unless defined($address) && length($address);

    my $number = Math::BigInt->new(0);

    my $zeroes = 0;
    $zeroes++ while $zeroes < length($address)
        && substr($address, $zeroes, 1) eq '1';

    for my $char (split //, $address) {
        my $digit = index($BASE58_ALPHABET, $char);

        die "Invalid Base58 character\n" if $digit < 0;

        $number->bmul(58)->badd($digit);
    }

    my $hex = $number->as_hex();
    $hex =~ s/\A0x//i;

    $hex = '0' . $hex if length($hex) % 2;

    my $bytes = length($hex) ? pack('H*', $hex) : '';

    return ("\x00" x $zeroes) . $bytes;
}

# Encode a 20-byte HASH160 as a TRU mainnet P2PKH address.
sub encode_p2pkh_address {
    my ($hash160) = @_;

    die "HASH160 must be exactly 40 hexadecimal characters\n"
        unless defined($hash160)
        && $hash160 =~ /\A[0-9a-fA-F]{40}\z/;

    my $payload =
        pack('C', MAINNET_P2PKH_VERSION) .
        pack('H*', $hash160);

    return _base58_encode($payload . _checksum($payload));
}

# Decode and validate a TRU mainnet P2PKH address.
sub decode_p2pkh_address {
    my ($address) = @_;

    my $raw = _base58_decode($address);

    die "Invalid Base58Check length\n"
        unless length($raw) == 25;

    my $payload = substr($raw, 0, 21);
    my $checksum = substr($raw, 21, 4);

    die "Base58Check checksum mismatch\n"
        unless _checksum($payload) eq $checksum;

    my $version = ord(substr($payload, 0, 1));

    die sprintf("Not a TRU mainnet P2PKH address (version 0x%02x)\n",
        $version)
        unless $version == MAINNET_P2PKH_VERSION;

    my $hash160 = unpack('H*', substr($payload, 1, 20));

    return {
        address      => $address,
        version      => $version,
        version_hex  => sprintf('%02x', $version),
        hash160      => $hash160,
        checksum_hex => unpack('H*', $checksum),
        raw_hex      => unpack('H*', $raw),
    };
}

# Parse Bitcoin-style script push-data instructions.
sub _parse_pushes {
    my ($hex) = @_;

    my @pushes;
    my @opcodes;
    my $pos = 0;
    my $length = length($hex);

    while ($pos + 2 <= $length) {
        my $opcode_hex = substr($hex, $pos, 2);
        my $opcode = hex($opcode_hex);
        $pos += 2;

        if ($opcode == 0) {
            push @opcodes, 'OP_0';
            push @pushes, {
                length => 0,
                hex    => '',
                ascii  => '',
            };
            next;
        }

        my $data_length;

        if ($opcode >= 1 && $opcode <= 75) {
            $data_length = $opcode;
        }
        elsif ($opcode == 76) {
            return (\@pushes, \@opcodes, 'Truncated OP_PUSHDATA1')
                if $pos + 2 > $length;

            $data_length = hex(substr($hex, $pos, 2));
            $pos += 2;
        }
        elsif ($opcode == 77) {
            return (\@pushes, \@opcodes, 'Truncated OP_PUSHDATA2')
                if $pos + 4 > $length;

            $data_length = hex(substr($hex, $pos, 4));
            $pos += 4;
        }
        elsif ($opcode == 78) {
            return (\@pushes, \@opcodes, 'Truncated OP_PUSHDATA4')
                if $pos + 8 > $length;

            $data_length = hex(substr($hex, $pos, 8));
            $pos += 8;
        }
        else {
            push @opcodes, sprintf('OP_%02X', $opcode);
            next;
        }

        my $hex_length = $data_length * 2;

        return (\@pushes, \@opcodes, 'Push-data exceeds remaining script')
            if $pos + $hex_length > $length;

        my $data = substr($hex, $pos, $hex_length);
        $pos += $hex_length;

        push @pushes, {
            length => $data_length,
            hex    => $data,
            ascii  => _ascii($data),
        };

        push @opcodes, "PUSH($data_length)";
    }

    return (\@pushes, \@opcodes, undef);
}

sub decode_script {
    my ($script_hex) = @_;

    return {
        type  => 'INVALID',
        error => 'Script is not valid even-length hexadecimal',
    } unless _hex_valid($script_hex);

    my $hex = lc($script_hex);

    # Standard TRU mainnet P2PKH.
    if ($hex =~ /\A76a914([0-9a-f]{40})88ac\z/) {
        my $hash160 = $1;

        return {
            type    => 'P2PKH',
            hash160 => $hash160,
            address => encode_p2pkh_address($hash160),
            hex     => $hex,
        };
    }

    # OP_RETURN and its pushed data.
    if ($hex =~ /\A6a/) {
        my $body = substr($hex, 2);
        my ($pushes, $opcodes, $error) = _parse_pushes($body);

        my $result = {
            type       => 'OP_RETURN',
            hex        => $hex,
            pushes     => $pushes,
            opcodes    => $opcodes,
            push_error => $error,
        };

        # TR09 commitment.
        if (@$pushes == 1
            && $pushes->[0]{length} == 36
            && $pushes->[0]{hex} =~ /\A54523039([0-9a-f]{64})\z/) {

            $result->{type} = 'TR09_COMMITMENT';
            $result->{commitment} = $1;
        }

        # TRU evolution marker.
        if (@$pushes >= 1
            && $pushes->[0]{hex} eq '5452555f45564f4c56455f5631') {

            $result->{type} = 'TRU_EVOLVE_V1';
            $result->{payload} = [
                @$pushes[1 .. $#$pushes]
            ] if @$pushes > 1;
        }

        return $result;
    }

    # Preserve unknown scripts without assigning unverified meaning.
    my ($pushes, $opcodes, $error) = _parse_pushes($hex);

    return {
        type       => 'UNKNOWN',
        hex        => $hex,
        pushes     => $pushes,
        opcodes    => $opcodes,
        push_error => $error,
    };
}

1;
