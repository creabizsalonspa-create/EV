import 'package:flutter_test/flutter_test.dart';
import 'package:creabiz_ev/money_input.dart';

void main() {
  const limit = 9007199254740991;
  test('native exact money input matches browser boundaries', () {
    expect(decimalMinor('٢٫٥٠',2),250);
    expect(decimalMinor('۲٫۵۰',2),250);
    expect(decimalMinor('  ٢٫٥٠  ',2),250);
    for (final value in ['-1','1.001','1e2','2,50','٢٬٥٠٠','10000.01','1\n2']) {
      expect(decimalMinor(value,2),isNull,reason:value);
    }
    expect(decimalMinor('1',0,maximum:-1),isNull);
    expect(decimalMinor('1',0,maximum:limit+1),isNull);
    expect(decimalMinor('9007199254740991',0,maximum:limit),limit);
    expect(decimalMinor('9007199254740992',0,maximum:limit),isNull);
    expect(decimalMinor('9007199254740.991',3,maximum:limit),limit);
    expect(decimalMinor('9007199254740.992',3,maximum:limit),isNull);
    expect(decimalMinor('0',0,maximum:0),0);
    expect(decimalMinor('1',0,maximum:0),isNull);
    for (final digits in [0,1,2,3]) {
      expect(decimalMinor(minorDecimal(limit,digits),digits,maximum:limit),limit);
      expect(()=>minorDecimal(limit+1,digits),throwsFormatException);
      for (final amount in [0,1,99,100,999999,1000000]) {
        expect(decimalMinor(minorDecimal(amount,digits),digits),amount);
      }
    }
  });
}
